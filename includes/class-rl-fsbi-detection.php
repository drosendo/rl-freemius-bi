<?php
/**
 * First-run detection of the account's commercial shape.
 *
 * The Freemius Payments API returns no commission, so the revenue share has to
 * be worked out from what the account actually looks like. This class pulls the
 * full payment history, computes the lifetime gross in USD (each payment at its
 * own date) and tests the documented commission models against the rate the
 * balances endpoint reports, picking the closest one and saying how close.
 *
 * @package    RL_Freemius_BI
 * @subpackage RL_Freemius_BI/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detect commission model, currencies, plans, cycles and WordPress.org presence.
 */
class RL_FSBI_Detection {

	/**
	 * Stored detection result.
	 */
	const OPTION_SUMMARY = 'rl_fsbi_detection_summary';

	/**
	 * Whether the administrator has accepted the detection result.
	 */
	const OPTION_ACCEPTED = 'rl_fsbi_detection_accepted';

	/**
	 * Legacy progressive tier boundaries and rates.
	 */
	const TIER_1_LIMIT = 1000.0;
	const TIER_1_RATE  = 27.0;
	const TIER_2_LIMIT = 5000.0;
	const TIER_2_RATE  = 17.0;
	const TIER_3_RATE  = 7.0;

	/**
	 * Date the current pricing started. A first payment before this, with no
	 * rate reported by Freemius, is evidence of the legacy progressive model.
	 */
	const NEW_PRICING_DATE = '2026-10-05';

	/**
	 * Option holding the checkpoint of a run in progress.
	 */
	const OPTION_STATE = 'rl_fsbi_detection_state';

	/**
	 * Option mirrored from the state for progress readers.
	 */
	const OPTION_PROGRESS = 'rl_fsbi_detection_progress';

	/**
	 * Seconds one batched step may spend pulling payments.
	 */
	const STEP_BUDGET = 5.0;

	/**
	 * Payment pages fetched in one batched step.
	 */
	const STEP_PAGES = 3;

	/**
	 * Seconds a claimed payments step stays owned before another request may take over.
	 */
	const LOCK_SECONDS = 12;

	/**
	 * Seconds a claimed finalising step stays owned. It reads the rate, plans and
	 * one WordPress.org probe per product, so it needs longer than a payments step.
	 */
	const FINALISE_LOCK_SECONDS = 30;

	/**
	 * Seconds without a checkpoint write after which a run counts as interrupted.
	 */
	const STALE_SECONDS = 40;

	/**
	 * Payment offset after which a product is abandoned.
	 */
	const OFFSET_CAP = 20000;

	/**
	 * WP-Cron action that advances a background run by one step.
	 */
	const CRON_HOOK = 'rl_fsbi_detection_cron';

	/**
	 * Set while an administrator asked a run to stop.
	 */
	const OPTION_CANCEL = 'rl_fsbi_detection_cancel';

	/**
	 * Settings manager.
	 *
	 * @var RL_FSBI_Settings_Manager
	 */
	private $settings;

	/**
	 * Summary being assembled, so the model chooser can see the account age.
	 *
	 * @var array
	 */
	private $current_summary = array();

	/**
	 * Constructor.
	 *
	 * @param RL_FSBI_Settings_Manager $settings Settings manager.
	 */
	public function __construct( $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Start a detection run and checkpoint it.
	 *
	 * @param array $plugin_ids Freemius product ids in scope.
	 * @param bool  $persist    Store the summary when the run completes.
	 * @return array State to step through; already `complete` when nothing can be read.
	 */
	public function start( array $plugin_ids, $persist = true ) {
		$plugin_ids = array_values( array_filter( array_map( 'intval', $plugin_ids ) ) );

		$state = array(
			'plugin_ids'   => $plugin_ids,
			'persist'      => (bool) $persist,
			'stage'        => 'payments',
			'plugin_index' => 0,
			'offset'       => 0,
			'count'        => 100,
			'started'      => time(),
			'updated'      => time(),
			'token'        => '',
			'locked_until' => 0,
			'progress'     => array( 'plugin_id' => 0, 'fetched' => 0 ),
			'acc'          => array(
				'gross_usd'  => 0.0,
				'currencies' => array(),
				'sales'      => array(),
				'plans'      => array(),
				'plugins'    => array(),
			),
			'summary'      => array(),
		);

		if ( empty( $plugin_ids ) ) {
			return $this->abort_run( $state, __( 'No products in scope, nothing to detect. Select at least one product under Settings -> Plugin Scope, then run detection again.', 'rl-freemius-bi' ) );
		}

		if ( ! $this->make_api() ) {
			return $this->abort_run( $state, __( 'Freemius credentials are missing, so the payment history cannot be read.', 'rl-freemius-bi' ) );
		}

		$this->save_state( $state );

		return $state;
	}

	/**
	 * End a run before any payment was read, keeping the reason as its warning.
	 *
	 * @param array  $state   State being built.
	 * @param string $warning Why nothing could be read.
	 * @return array Completed state.
	 */
	private function abort_run( array $state, $warning ) {
		$state['summary'] = $this->base_summary();
		$state['summary']['warnings'][] = $warning;
		$state['stage']   = 'complete';
		$state['updated'] = time();

		return $state;
	}

	/**
	 * Run detection for the given products in one go.
	 *
	 * The same steps a batched request walks, with the whole budget in one
	 * request. Used by the plain-link fallback (no JavaScript) and by the CLI.
	 *
	 * @param array $plugin_ids Freemius product ids in scope.
	 * @param bool  $persist    Store the summary.
	 * @return array
	 */
	public function run( array $plugin_ids, $persist = true ) {
		$state = $this->start( $plugin_ids, $persist );

		$guard = 0;
		while ( 'complete' !== $state['stage'] && $guard < 5000 ) {
			$state = $this->step( $state, 60.0, 100 );
			$guard++;
		}

		return $this->finish_state( $state );
	}

	/**
	 * Advance a run by one bounded step and checkpoint it.
	 *
	 * A step pulls at most a few pages of payments (or builds the summary), so a
	 * request never sits on the whole history. The checkpoint is written after
	 * every page: a refresh, a closed tab or a host timeout then costs at most
	 * the page in flight, and the next request continues from the saved offset
	 * instead of pulling the history again.
	 *
	 * @param array $state  Run state.
	 * @param float $budget Seconds this step may spend pulling payments.
	 * @param int   $pages  Maximum payment pages this step may pull.
	 * @return array Updated state; `stage` is `complete` when the summary is ready.
	 */
	public function step( array $state, $budget = self::STEP_BUDGET, $pages = self::STEP_PAGES ) {
		if ( 'complete' === (string) ( $state['stage'] ?? '' ) ) {
			return $state;
		}

		if ( $this->is_cancel_requested() ) {
			$state['stage']   = 'cancelled';
			$state['updated'] = time();

			return $state;
		}

		$api = $this->make_api();

		if ( ! $api ) {
			return $this->abort_run( $state, __( 'Freemius credentials are missing, so the payment history cannot be read.', 'rl-freemius-bi' ) );
		}

		if ( 'finalise' === $state['stage'] ) {
			$state['summary'] = $this->assemble_summary( $state, $api );
			$state['stage']   = 'complete';
			$state['updated'] = time();

			return $state;
		}

		$plugin_ids = (array) $state['plugin_ids'];
		$deadline   = microtime( true ) + max( 1.0, (float) $budget );
		$remaining  = max( 1, (int) $pages );

		while ( $remaining > 0 ) {
			$index = (int) $state['plugin_index'];

			if ( $index >= count( $plugin_ids ) ) {
				break;
			}

			$plugin_id = (int) $plugin_ids[ $index ];
			$page      = $api->retrieve_payments( $plugin_id, array( 'count' => (int) $state['count'], 'offset' => (int) $state['offset'] ) );
			$rows      = array_values( array_filter( (array) $page, 'is_array' ) );

			if ( empty( $rows ) ) {
				// Nothing left for this product: record it even when it sold nothing,
				// then move to the next one.
				if ( ! isset( $state['acc']['plugins'][ $plugin_id ] ) ) {
					$state['acc']['plugins'][ $plugin_id ] = array( 'payments' => 0, 'gross_usd' => 0.0 );
				}

				$state['plugin_index'] = $index + 1;
				$state['offset']       = 0;
				$remaining--;
				continue;
			}

			$page_gross = $this->gross_in_usd( $rows, $state['acc']['currencies'], $state['acc']['sales'] );
			$state['acc']['gross_usd'] += $page_gross;

			if ( ! isset( $state['acc']['plugins'][ $plugin_id ] ) ) {
				$state['acc']['plugins'][ $plugin_id ] = array( 'payments' => 0, 'gross_usd' => 0.0 );
			}
			$state['acc']['plugins'][ $plugin_id ]['payments']  += count( $rows );
			$state['acc']['plugins'][ $plugin_id ]['gross_usd'] += $page_gross;

			foreach ( $rows as $payment ) {
				$plan_id = (int) ( $payment['plan_id'] ?? 0 );
				if ( $plan_id > 0 ) {
					$state['acc']['plans'][] = $plan_id;
				}
			}

			$state['offset']   += (int) $state['count'];
			$state['updated']  = time();
			$state['progress'] = array(
				'plugin_id' => $plugin_id,
				'fetched'   => (int) $state['acc']['plugins'][ $plugin_id ]['payments'],
			);

			$this->save_state( $state );

			$remaining--;

			// Stop between pages: the checkpoint already holds everything read so far.
			if ( $this->is_cancel_requested() ) {
				$state['stage']   = 'cancelled';
				$state['updated'] = time();

				return $state;
			}

			if ( (int) $state['offset'] > self::OFFSET_CAP ) {
				$this->log( 'payment pull capped', array( 'plugin_id' => $plugin_id, 'offset' => (int) $state['offset'] ) );
				$state['plugin_index'] = $index + 1;
				$state['offset']       = 0;
				continue;
			}

			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}

		if ( (int) $state['plugin_index'] >= count( $plugin_ids ) ) {
			$state['stage'] = 'finalise';
		}

		$state['updated'] = time();
		$this->save_state( $state );

		return $state;
	}

	/**
	 * Store the completed summary and drop the checkpoint.
	 *
	 * A cancelled or aborted state carries no summary, so nothing is written:
	 * whatever the previous summary said stays exactly as it was.
	 *
	 * @param array $state Completed state.
	 * @return array Summary.
	 */
	public function finish_state( array $state ) {
		$summary = is_array( $state['summary'] ?? null ) ? $state['summary'] : array();

		if ( ! empty( $summary ) && ! empty( $state['persist'] ) ) {
			$this->settings->update_option( self::OPTION_SUMMARY, $summary );
			$this->settings->update_option( self::OPTION_ACCEPTED, '' );
		}

		$this->clear_state();
		$this->unschedule();
		$this->clear_cancel();

		return $summary;
	}

	/**
	 * Arrange the next background step.
	 *
	 * The run is driven by WP-Cron single events rather than by the browser, so
	 * closing the page does not stop it: each tick schedules the following one.
	 * A tick is skipped if a sooner one is already on the calendar, so a
	 * double-click cannot stack events.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	public function schedule_next( $delay = 0 ) {
		$delay = max( 0, (int) $delay );
		$next  = wp_next_scheduled( self::CRON_HOOK );

		if ( ! $next || $next > time() + $delay ) {
			wp_schedule_single_event( time() + $delay, self::CRON_HOOK );
		}

		if ( ! wp_doing_cron() ) {
			spawn_cron();
		}
	}

	/**
	 * Put a background tick on the calendar when none is pending.
	 *
	 * A tick that dies mid-step (host kill, timeout) never schedules its own
	 * successor. Without this the checkpoint would sit still until someone
	 * pressed Resume; the notice and the progress poll call it instead, so a
	 * run continues on its own as soon as the site sees another request.
	 *
	 * @return bool True when a tick was scheduled by this call.
	 */
	public function ensure_scheduled() {
		if ( wp_next_scheduled( self::CRON_HOOK ) ) {
			return false;
		}

		if ( $this->is_cancel_requested() ) {
			return false;
		}

		wp_schedule_single_event( time(), self::CRON_HOOK );

		if ( ! wp_doing_cron() ) {
			spawn_cron();
		}

		return true;
	}

	/**
	 * Remove every pending background tick.
	 *
	 * @return void
	 */
	public function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Ask the run to stop; a step in flight checks this between pages.
	 *
	 * @return void
	 */
	public function request_cancel() {
		update_option( self::OPTION_CANCEL, time(), false );
	}

	/**
	 * Whether a stop was requested and not yet handled.
	 *
	 * @return bool
	 */
	public function is_cancel_requested() {
		return false !== get_option( self::OPTION_CANCEL, false );
	}

	/**
	 * Forget the stop request once it has been acted on.
	 *
	 * @return void
	 */
	public function clear_cancel() {
		delete_option( self::OPTION_CANCEL );
	}

	/**
	 * Persist the checkpoint and mirror the progress line.
	 *
	 * @param array $state Run state.
	 * @return void
	 */
	public function save_state( array $state ) {
		update_option( self::OPTION_STATE, $state, false );
		update_option( self::OPTION_PROGRESS, array(
			'stage'     => (string) $state['stage'],
			'plugin_id' => (int) ( $state['progress']['plugin_id'] ?? 0 ),
			'fetched'   => (int) ( $state['progress']['fetched'] ?? 0 ),
			'started'   => (int) $state['started'],
			'at'        => (int) $state['updated'],
		), false );
	}

	/**
	 * Load the checkpoint of a run in progress.
	 *
	 * @return array|null Null when there is no unfinished run.
	 */
	public function load_state() {
		$state = get_option( self::OPTION_STATE, array() );

		if ( ! is_array( $state ) || empty( $state['plugin_ids'] ) || empty( $state['stage'] ) || empty( $state['acc'] ) ) {
			return null;
		}

		return $state;
	}

	/**
	 * Drop the checkpoint.
	 *
	 * @return void
	 */
	public function clear_state() {
		delete_option( self::OPTION_STATE );
		delete_option( self::OPTION_PROGRESS );
	}

	/**
	 * Whether another request is currently stepping this run.
	 *
	 * @param array $state Run state.
	 * @return bool
	 */
	public function is_busy( array $state ) {
		return (int) ( $state['locked_until'] ?? 0 ) > time();
	}

	/**
	 * Take ownership of the run for one step.
	 *
	 * A step that dies (refresh, closed tab, host timeout) leaves the claim to
	 * expire; the next request then continues from the last checkpoint.
	 *
	 * @param array $state Run state.
	 * @return array State carrying this request's token.
	 */
	public function claim( array $state ) {
		$window = 'finalise' === $state['stage'] ? self::FINALISE_LOCK_SECONDS : self::LOCK_SECONDS;

		$state['token']        = wp_generate_password( 12, false, false );
		$state['locked_until'] = time() + $window;

		return $state;
	}

	/**
	 * Hand the run back so the next step can be requested immediately.
	 *
	 * @param array $state Run state.
	 * @return array
	 */
	public function release( array $state ) {
		$state['token']        = '';
		$state['locked_until'] = 0;

		return $state;
	}

	/**
	 * What the notice and the runner report about a run.
	 *
	 * @param array $state Run state.
	 * @return array{stage:string,plugin_id:int,fetched:int,started:int,updated:int,stale:bool,busy:bool,done:bool}
	 */
	public function describe( array $state ) {
		$updated = (int) ( $state['updated'] ?? 0 );
		$stage   = (string) $state['stage'];

		return array(
			'stage'     => $stage,
			'plugin_id' => (int) ( $state['progress']['plugin_id'] ?? 0 ),
			'fetched'   => (int) ( $state['progress']['fetched'] ?? 0 ),
			'started'   => (int) ( $state['started'] ?? 0 ),
			'updated'   => $updated,
			'age'       => max( 0, time() - $updated ),
			'elapsed'   => max( 0, time() - (int) ( $state['started'] ?? 0 ) ),
			'stale'     => ( time() - $updated ) > self::STALE_SECONDS,
			'busy'      => $this->is_busy( $state ),
			'cancelled' => 'cancelled' === $stage,
			'done'      => 'complete' === $stage,
			'scheduled' => (bool) wp_next_scheduled( self::CRON_HOOK ),
		);
	}

	/**
	 * One line describing where a run is, for the notice.
	 *
	 * @param array $progress As returned by describe().
	 * @return string
	 */
	public function describe_progress( array $progress ) {
		if ( 'finalise' === (string) ( $progress['stage'] ?? '' ) ) {
			return __( 'Reading the account rate, plans and WordPress.org data…', 'rl-freemius-bi' );
		}

		if ( 0 === (int) ( $progress['plugin_id'] ?? 0 ) ) {
			return __( 'Reading your payment history…', 'rl-freemius-bi' );
		}

		return sprintf(
			/* translators: 1: Freemius product id, 2: payments read so far */
			__( 'Reading payments for product %1$s — %2$s so far', 'rl-freemius-bi' ),
			(int) $progress['plugin_id'],
			number_format_i18n( (int) ( $progress['fetched'] ?? 0 ) )
		);
	}

	/**
	 * Summary skeleton with every key the notice reads.
	 *
	 * @return array
	 */
	private function base_summary() {
		return array(
			'ran_at'             => current_time( 'mysql' ),
			'plugins'            => array(),
			'model'              => '',
			'model_label'        => '',
			'marginal_rate'      => 0.0,
			'lifetime_average'   => 0.0,
			'observed_rate'      => 0.0,
			'confidence'         => 0.0,
			'comparison'         => array(),
			'currencies'         => array(),
			'plans'              => array(),
			'cycles'             => array(),
			'active_installs'    => 0,
			'wporg'              => array(),
			'lifetime_gross_usd' => 0.0,
			'warnings'           => array(),
		);
	}

	/**
	 * Build the summary from everything the steps accumulated.
	 *
	 * @param array       $state Run state after the payments stage.
	 * @param RL_FSBI_API $api   API client.
	 * @return array
	 */
	private function assemble_summary( array $state, $api ) {
		$plugin_ids = (array) $state['plugin_ids'];
		$acc        = (array) $state['acc'];
		$summary    = $this->base_summary();

		foreach ( (array) $acc['plugins'] as $plugin_id => $entry ) {
			$summary['plugins'][ (int) $plugin_id ] = array(
				'payments'  => (int) ( $entry['payments'] ?? 0 ),
				'gross_usd' => round( (float) ( $entry['gross_usd'] ?? 0 ), 2 ),
			);
		}

		$lifetime_gross_usd = (float) $acc['gross_usd'];

		// Where each tier boundary falls in time, so a month can be costed by
		// each payment's position in the lifetime cumulative rather than by an
		// average applied to everything.
		$tier_index = $this->build_tier_index( (array) $acc['sales'] );
		$summary['first_payment_date'] = $tier_index['first_date'];
		$summary['tier_dates']         = $tier_index['tier_dates'];

		$summary['lifetime_gross_usd'] = round( $lifetime_gross_usd, 2 );
		$summary['currencies']         = array_values( array_unique( (array) $acc['currencies'] ) );

		$observed = $this->observed_rate( $plugin_ids, $api );
		$summary['observed_rate'] = $observed;

		$models = $this->evaluate_models( $lifetime_gross_usd, $observed );
		$summary['comparison'] = $models;

		$this->current_summary = $summary;

		$chosen = $this->choose_model( $models, $observed );
		$summary['model']              = $chosen['model'];
		$summary['assumed']            = ! empty( $chosen['assumed'] );
		$summary['basis']              = (string) ( $chosen['basis'] ?? '' );
		$summary['model_label']        = $chosen['label'];
		$summary['marginal_rate']      = $chosen['marginal_rate'];
		$summary['lifetime_average']   = $chosen['lifetime_average'];
		$summary['confidence']         = $chosen['confidence'];

		if ( $observed <= 0 ) {
			$summary['warnings'][] = __( 'Freemius reports no commission rate for this account, so the model is a guess until a rate is set. Net revenue uses gross minus refunds and gateway fees in the meantime.', 'rl-freemius-bi' );
		}

		$this->detect_plans_and_cycles( $plugin_ids, $summary, $api, (array) $acc['plans'] );
		$this->detect_installs_and_wporg( $plugin_ids, $summary );

		$this->log( 'detection finished', array(
			'model'    => $summary['model'],
			'gross'    => $summary['lifetime_gross_usd'],
			'average'  => $summary['lifetime_average'],
			'observed' => $observed,
		) );

		return $summary;
	}

	/**
	 * Commission on a lifetime gross under the legacy progressive tiers.
	 *
	 * @param float $gross Lifetime gross.
	 * @return float
	 */
	public static function progressive_commission( $gross ) {
		$gross = max( 0.0, (float) $gross );
		$first = min( $gross, self::TIER_1_LIMIT );
		$second = min( max( $gross - self::TIER_1_LIMIT, 0.0 ), self::TIER_2_LIMIT - self::TIER_1_LIMIT );
		$third = max( $gross - self::TIER_2_LIMIT, 0.0 );

		return ( $first * self::TIER_1_RATE / 100 ) + ( $second * self::TIER_2_RATE / 100 ) + ( $third * self::TIER_3_RATE / 100 );
	}

	/**
	 * Marginal rate that applies to the next dollar of lifetime gross.
	 *
	 * @param float $gross Lifetime gross.
	 * @return float
	 */
	public static function progressive_marginal_rate( $gross ) {
		$gross = (float) $gross;

		if ( $gross <= self::TIER_1_LIMIT ) {
			return self::TIER_1_RATE;
		}

		if ( $gross <= self::TIER_2_LIMIT ) {
			return self::TIER_2_RATE;
		}

		return self::TIER_3_RATE;
	}

	/**
	 * Current plan: two percentages plus a fixed fee per transaction.
	 *
	 * @return float
	 */
	public static function current_model_rate() {
		return 3.8 + 2.3;
	}

	/**
	 * Build the comparison table for every documented model.
	 *
	 * @param float $gross    Lifetime gross in USD.
	 * @param float $observed Rate reported by balances, as a percentage.
	 * @return array
	 */
	private function evaluate_models( $gross, $observed ) {
		$progressive = self::progressive_commission( $gross );
		$progressive_avg = $gross > 0 ? ( $progressive / $gross ) * 100 : 0.0;
		$current_avg = self::current_model_rate();

		$rows = array(
			'legacy'  => array(
				'label' => __( 'Legacy progressive (27% to $1,000, 17% to $5,000, 7% after)', 'rl-freemius-bi' ),
				'average' => round( $progressive_avg, 2 ),
				'marginal_rate' => self::progressive_marginal_rate( $gross ),
				'commission_usd' => round( $progressive, 2 ),
			),
			'current' => array(
				'label' => __( 'Current (3.8% + 2.3% + fixed fee)', 'rl-freemius-bi' ),
				'average' => round( $current_avg, 2 ),
				'marginal_rate' => $current_avg,
				'commission_usd' => round( $gross * $current_avg / 100, 2 ),
			),
			'flat'    => array(
				'label' => __( 'Flat percentage', 'rl-freemius-bi' ),
				'average' => round( $observed, 2 ),
				'marginal_rate' => $observed,
				'commission_usd' => round( $gross * $observed / 100, 2 ),
			),
		);

		foreach ( $rows as $key => $row ) {
			$rows[ $key ]['difference'] = round( abs( $row['average'] - $observed ), 2 );
		}

		return $rows;
	}

	/**
	 * Pick the model closest to the observed rate.
	 *
	 * - Legacy wins outright when it is within one percentage point, which is
	 *   the documented tolerance for the progressive tiers.
	 * - Otherwise the closest of Current and Flat wins; Flat is the observed
	 *   rate itself, so it is only chosen when nothing else explains it.
	 *
	 * @param array $models   Comparison rows.
	 * @param float $observed Observed rate.
	 * @return array
	 */
	private function choose_model( $models, $observed ) {
		$legacy = $models['legacy'];

		if ( $observed > 0 && $legacy['difference'] <= 1.0 ) {
			return array(
				'model' => 'legacy',
				'label' => __( 'Legacy progressive (auto-detected)', 'rl-freemius-bi' ),
				'marginal_rate' => $legacy['marginal_rate'],
				'lifetime_average' => $legacy['average'],
				'confidence' => $this->confidence( $legacy['difference'], $observed ),
			);
		}

		// No rate from Freemius: account age is the evidence. A first payment
		// before the current pricing started means the account was onboarded under
		// the legacy tiers, so assume progressive - clearly marked as assumed, and
		// applied only if the administrator accepts it.
		if ( $observed <= 0 ) {
			$first_date = (string) ( $this->current_summary['first_payment_date'] ?? '' );
			$assumed    = '' !== $first_date && $first_date < self::NEW_PRICING_DATE;

			if ( $assumed ) {
				return array(
					'model' => 'legacy',
					'label' => __( 'Legacy progressive (assumed from account age)', 'rl-freemius-bi' ),
					'marginal_rate' => $legacy['marginal_rate'],
					'lifetime_average' => $legacy['average'],
					'confidence' => 0.0,
					'assumed' => true,
					'basis' => sprintf(
						/* translators: 1: first payment date, 2: pricing date */
						__( 'First payment on %1$s, before the current pricing started on %2$s, and Freemius reports no rate. Confirm in Freemius -> Earnings -> Payouts Information -> Fees Breakdown.', 'rl-freemius-bi' ),
						$first_date,
						self::NEW_PRICING_DATE
					),
				);
			}

			return array(
				'model' => 'unknown',
				'label' => __( 'Unknown - no rate reported by Freemius', 'rl-freemius-bi' ),
				'marginal_rate' => 0.0,
				'lifetime_average' => 0.0,
				'confidence' => 0.0,
				'assumed' => false,
			);
		}

		if ( $observed > 0 && $models['current']['difference'] < $models['legacy']['difference'] ) {
			return array(
				'model' => 'current',
				'label' => __( 'Current plan, 3.8% + 2.3% + fixed fee (auto-detected)', 'rl-freemius-bi' ),
				'marginal_rate' => $models['current']['marginal_rate'],
				'lifetime_average' => $models['current']['average'],
				'confidence' => $this->confidence( $models['current']['difference'], $observed ),
			);
		}

		return array(
			'model' => 'flat',
			'label' => $observed > 0
				? __( 'Flat percentage (auto-detected)', 'rl-freemius-bi' )
				: __( 'Unknown - no rate reported by Freemius', 'rl-freemius-bi' ),
			'marginal_rate' => $observed,
			'lifetime_average' => $observed,
			'confidence' => $observed > 0 ? $this->confidence( 0.0, $observed ) : 0.0,
		);
	}

	/**
	 * Turn a difference into a 0-100 confidence, rounded.
	 *
	 * @param float $difference Percentage points away from the observed rate.
	 * @param float $observed   Observed rate.
	 * @return float
	 */
	private function confidence( $difference, $observed ) {
		if ( $observed <= 0 ) {
			return 0.0;
		}

		$score = max( 0.0, 100.0 - ( $difference / $observed ) * 100.0 );

		return round( $score, 1 );
	}

	/**
	 * Rate Freemius reports for the account, as a percentage.
	 *
	 * @param array           $plugin_ids Products in scope.
	 * @param RL_FSBI_API|null $api       API client, used when nothing is synced yet.
	 * @return float
	 */
	private function observed_rate( array $plugin_ids, $api = null ) {
		global $wpdb;

		$table = $wpdb->prefix . 'rl_fsbi_balances';
		$ids   = implode( ',', array_map( 'intval', $plugin_ids ) );

		// Scoped to the products being detected: a demo or local product must
		// never decide the rate for a real one.
		$rates = $wpdb->get_col( "SELECT commission_rate FROM {$table} WHERE commission_rate > 0 AND app_id IN ({$ids})" );

		if ( ! empty( $rates ) ) {
			return round( array_sum( array_map( 'floatval', $rates ) ) / count( $rates ), 2 );
		}

		// On a fresh install the balances table is still empty because no sync
		// has run. The rate the table is filled from is the one Freemius reports
		// for each product, so read it from there rather than concluding that no
		// rate exists and guessing the model from the account's age.
		if ( ! $api ) {
			return 0.0;
		}

		$api_rates = array();
		foreach ( $plugin_ids as $plugin_id ) {
			$balance = $api->retrieve_balance( (int) $plugin_id );
			if ( is_array( $balance ) && ! empty( $balance['commission_rate'] ) ) {
				$api_rates[] = (float) $balance['commission_rate'];
			}
		}

		if ( empty( $api_rates ) ) {
			return 0.0;
		}

		return round( array_sum( $api_rates ) / count( $api_rates ), 2 );
	}

	/**
	 * Lifetime gross of sales in USD, each payment at its own date.
	 *
	 * Only sale rows count: refunds, chargebacks and disputes are not revenue.
	 *
	 * @param array $payments           Raw payment payloads.
	 * @param array $currencies_seen    Collected currencies, by reference.
	 * @return float
	 */
	private function gross_in_usd( array $payments, array &$currencies_seen, array &$sales = array() ) {
		$total = 0.0;

		foreach ( $payments as $payment ) {
			$type = strtolower( (string) ( $payment['type'] ?? '' ) );
			if ( '' !== $type && 'payment' !== $type ) {
				continue;
			}

			$gross = (float) ( $payment['gross'] ?? 0 );
			if ( $gross <= 0 ) {
				continue;
			}

			$currency = strtoupper( (string) ( $payment['currency'] ?? 'USD' ) );
			if ( ! in_array( $currency, $currencies_seen, true ) ) {
				$currencies_seen[] = $currency;
			}

			$date = isset( $payment['created'] ) ? substr( (string) $payment['created'], 0, 10 ) : '';
			$usd  = $this->to_usd( $gross, $currency, $date );
			$total += $usd;
			$sales[] = array( 'date' => $date, 'usd' => $usd );
		}

		return $total;
	}

	/**
	 * Date at which each progressive tier boundary is crossed.
	 *
	 * Walking the sales in date order gives, for any later payment, the tier it
	 * falls into: everything up to the $1,000 boundary is charged 27%, up to
	 * $5,000 is charged 17%, and anything after is charged 7%.
	 *
	 * @param array $sales Dated USD sales.
	 * @return array{first_date:string,tier_dates:array}
	 */
	private function build_tier_index( array $sales ) {
		usort( $sales, static function ( $a, $b ) {
			return strcmp( (string) $a['date'], (string) $b['date'] );
		} );

		$cumulative = 0.0;
		$first_date = '';
		$tier_dates = array( 'tier1' => '', 'tier2' => '' );

		foreach ( $sales as $sale ) {
			if ( '' === $first_date && '' !== (string) $sale['date'] ) {
				$first_date = (string) $sale['date'];
			}

			$cumulative += (float) $sale['usd'];

			if ( '' === $tier_dates['tier1'] && $cumulative >= self::TIER_1_LIMIT ) {
				$tier_dates['tier1'] = (string) $sale['date'];
			}

			if ( '' === $tier_dates['tier2'] && $cumulative >= self::TIER_2_LIMIT ) {
				$tier_dates['tier2'] = (string) $sale['date'];
			}
		}

		$this->log( 'tier index', array(
			'first_date' => $first_date,
			'tier_dates' => $tier_dates,
			'cumulative' => round( $cumulative, 2 ),
		) );

		return array( 'first_date' => $first_date, 'tier_dates' => $tier_dates );
	}

	/**
	 * Convert an amount to USD at the payment date.
	 *
	 * Uses the same converter the dashboards use, so detection and reporting
	 * cannot disagree about what a dollar is.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Source currency.
	 * @param string $date     Y-m-d.
	 * @return float
	 */
	private function to_usd( $amount, $currency, $date ) {
		if ( 'USD' === $currency || '' === $currency ) {
			return (float) $amount;
		}

		$converter = new RL_FSBI_Admin( 'rl-freemius-bi', defined( 'RL_FSBI_VERSION' ) ? RL_FSBI_VERSION : '' );

		return (float) $converter->convert_currency_amount( (float) $amount, $currency, 'USD', $date );
	}

	/**
	 * Plans and billing cycles seen in the synced subscriptions.
	 *
	 * @param array            $plugin_ids    Products in scope.
	 * @param array            $summary       Summary, by reference.
	 * @param RL_FSBI_API|null $api           API client, used when nothing is synced yet.
	 * @param array            $payment_plans Plan ids seen in the pulled payments.
	 * @return void
	 */
	private function detect_plans_and_cycles( array $plugin_ids, array &$summary, $api = null, array $payment_plans = array() ) {
		global $wpdb;

		$table = $wpdb->prefix . 'rl_fsbi_subscriptions';
		$ids   = implode( ',', array_map( 'intval', $plugin_ids ) );

		$plans = $wpdb->get_col( "SELECT DISTINCT plan_id FROM {$table} WHERE plugin_id IN ({$ids}) AND plan_id > 0" );
		$cycles = $wpdb->get_col( "SELECT DISTINCT billing_cycle FROM {$table} WHERE plugin_id IN ({$ids}) AND billing_cycle IS NOT NULL AND billing_cycle <> ''" );

		// A fresh install has not synced yet, so both tables are empty while the
		// account has been selling for years. Reporting no plans and no cycles
		// reads as a broken detection, so fall back to what Freemius answers.
		if ( empty( $plans ) && ! empty( $payment_plans ) ) {
			$plans = $payment_plans;
		}

		if ( ( empty( $plans ) || empty( $cycles ) ) && $api ) {
			foreach ( $plugin_ids as $plugin_id ) {
				$rows = $api->retrieve_subscriptions( (int) $plugin_id, array( 'count' => 50, 'offset' => 0 ) );

				foreach ( (array) $rows as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}

					if ( ! empty( $row['plan_id'] ) ) {
						$plans[] = (int) $row['plan_id'];
					}

					if ( ! empty( $row['billing_cycle'] ) ) {
						$cycles[] = (string) $row['billing_cycle'];
					}
				}
			}
		}

		$summary['plans']  = array_values( array_unique( array_map( 'intval', $plans ) ) );
		$summary['cycles'] = array_values( array_unique( array_map( 'strval', $cycles ) ) );

		$this->log( 'plans and cycles', array( 'plans' => $summary['plans'], 'cycles' => $summary['cycles'] ) );
	}

	/**
	 * Active installs from the synced catalog and a WordPress.org slug probe.
	 *
	 * @param array $plugin_ids Products in scope.
	 * @param array $summary    Summary, by reference.
	 * @return void
	 */
	private function detect_installs_and_wporg( array $plugin_ids, array &$summary ) {
		$catalog = $this->settings->get_option( 'rl_fsbi_plugins_catalog', array() );
		$catalog = is_array( $catalog ) ? $catalog : array();
		$total   = 0;

		foreach ( $plugin_ids as $plugin_id ) {
			$entry = $catalog[ (string) $plugin_id ] ?? array();
			$total += (int) ( $entry['active_installs'] ?? 0 );

			$slug = sanitize_title( (string) ( $entry['slug'] ?? '' ) );
			if ( '' === $slug ) {
				$summary['wporg'][ $plugin_id ] = array( 'slug' => '', 'found' => false, 'reason' => 'no freemius slug' );
				continue;
			}

			$result = $this->probe_wporg( $slug );
			$summary['wporg'][ $plugin_id ] = $result;

			// Prefill the slug field, but never overwrite a manual value.
			if ( ! empty( $result['found'] ) ) {
				$current = (string) $this->settings->get_option( 'rl_fsbi_wporg_slug_' . (int) $plugin_id, '' );
				if ( '' === trim( $current ) ) {
					$this->settings->update_option( 'rl_fsbi_wporg_slug_' . (int) $plugin_id, $slug );
					$this->log( 'wporg slug prefilled', array( 'plugin_id' => $plugin_id, 'slug' => $slug ) );
				}
			}
		}

		$summary['active_installs'] = $total;
	}

	/**
	 * Ask WordPress.org whether a slug exists.
	 *
	 * @param string $slug Plugin slug.
	 * @return array{slug:string,found:bool,active_installs:int,version:string,reason:string}
	 */
	private function probe_wporg( $slug ) {
		$url = add_query_arg(
			array( 'action' => 'plugin_information', 'request[slug]' => $slug ),
			'https://api.wordpress.org/plugins/info/1.2/'
		);

		$response = wp_remote_get( $url, array( 'timeout' => 8, 'headers' => array( 'Accept' => 'application/json' ) ) );

		if ( is_wp_error( $response ) ) {
			$this->log( 'wporg probe failed', array( 'slug' => $slug, 'error' => $response->get_error_message() ) );

			return array( 'slug' => $slug, 'found' => false, 'active_installs' => 0, 'version' => '', 'reason' => $response->get_error_message() );
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) || ! empty( $body['error'] ) ) {
			return array( 'slug' => $slug, 'found' => false, 'active_installs' => 0, 'version' => '', 'reason' => 'not found on WordPress.org' );
		}

		return array(
			'slug' => $slug,
			'found' => true,
			'active_installs' => (int) ( $body['active_installs'] ?? 0 ),
			'version' => (string) ( $body['version'] ?? '' ),
			'reason' => '',
		);
	}

	/**
	 * Build the Freemius API client from the stored credentials.
	 *
	 * @return RL_FSBI_API|null
	 */
	private function make_api() {
		$developer_id = (string) $this->settings->get_option( 'rl_fsbi_developer_id', '' );
		$public_key   = (string) $this->settings->get_option( 'rl_fsbi_public_key', '' );
		$secret_key   = (string) $this->settings->get_option( 'rl_fsbi_secret_key', '' );

		if ( '' === $developer_id || '' === $secret_key ) {
			return null;
		}

		return new RL_FSBI_API( $developer_id, $public_key, $secret_key );
	}

	/**
	 * Write a detection step to the PHP log when Debug Mode is on.
	 *
	 * @param string $message Message.
	 * @param mixed  $data    Optional payload.
	 * @return void
	 */
	private function log( $message, $data = null ) {
		if ( ! $this->settings->is_debug_mode() ) {
			return;
		}

		$suffix = null === $data ? '' : ' ' . wp_json_encode( $data );
		error_log( '[rl-fsbi] detect: ' . $message . $suffix ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
