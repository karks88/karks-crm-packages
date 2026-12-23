<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Offers package usage reports as optional attachments in karks-crm's
 * Email Invoice modal, via its kcrm_invoice_email_attachments filter (a
 * no-op on karks-crm versions that predate it).
 *
 * Packages aren't linked to invoices, so this offers the invoice customer's
 * packages -- plus its Jobs' and, for a Job, its parent's, the same rollup
 * the customer profile's Packages section uses. Active packages are always
 * offered. Exhausted/expired ones are offered for RECENT_DAYS after they
 * ended, since that's when a final usage report is most likely to be sent.
 */
class KCRM_Pkg_Email_Attachments {

	/** How long after an exhausted/expired package ended it's still offered. */
	const RECENT_DAYS = 90;

	/** Slug prefix for the filter's option keys; the package id follows it. */
	const SLUG_PREFIX = 'kcrmpkg_';

	/**
	 * kcrm_invoice_email_attachments callback.
	 *
	 * @param array       $options
	 * @param object      $invoice
	 * @param object|null $customer
	 */
	public static function register( $options, $invoice, $customer ) {
		if ( ! $invoice || ! class_exists( '\Dompdf\Dompdf' ) ) {
			return $options;
		}

		$customer_names = array();
		foreach ( self::eligible_packages( $invoice ) as $package ) {
			$label = KCRM_Pkg_Package::is_term( $package )
				/* translators: %s: package description (service and dates). */
				? __( 'Term summary: %s', 'karks-crm-packages' )
				/* translators: %s: package description (service and dates). */
				: __( 'Usage report: %s', 'karks-crm-packages' );
			$label = sprintf( $label, self::describe( $package ) );

			// Name the customer when the package belongs to a Job/parent rather than the invoiced customer itself.
			if ( (int) $package->customer_id !== (int) $invoice->customer_id ) {
				if ( ! isset( $customer_names[ $package->customer_id ] ) ) {
					$owner = KCRM_Customer::find( $package->customer_id );
					$customer_names[ $package->customer_id ] = $owner ? KCRM_Customer::display_name( $owner ) : '';
				}
				if ( '' !== $customer_names[ $package->customer_id ] ) {
					$label .= ' — ' . $customer_names[ $package->customer_id ];
				}
			}

			$package_id = (int) $package->id;
			$options[ self::SLUG_PREFIX . $package_id ] = array(
				'label'    => $label,
				'generate' => function ( $invoice ) use ( $package_id ) {
					return self::generate( $package_id, $invoice );
				},
			);
		}

		return $options;
	}

	/**
	 * Builds one package's report for an invoice email. Re-checks that the
	 * package is still one this invoice would be offered, rather than trusting
	 * the id captured when the modal rendered.
	 *
	 * @return array|null array( 'filename' => string, 'bytes' => string ), or null.
	 */
	private static function generate( $package_id, $invoice ) {
		$eligible = wp_list_pluck( self::eligible_packages( $invoice ), 'id' );
		if ( ! in_array( (int) $package_id, array_map( 'intval', $eligible ), true ) ) {
			return null;
		}

		$package = KCRM_Pkg_Package::find( $package_id );
		if ( ! $package ) {
			return null;
		}

		return array(
			'filename' => KCRM_Pkg_PDF::package_report_filename( $package ),
			'bytes'    => KCRM_Pkg_PDF::package_report_bytes( $package ),
		);
	}

	/** The invoice's company's packages for its customer rollup that are active or recently ended, newest first. */
	private static function eligible_packages( $invoice ) {
		$customer = KCRM_Customer::find( $invoice->customer_id );
		if ( ! $customer ) {
			return array();
		}

		$customer_ids = array_merge( array( (int) $customer->id ), array_map( 'intval', wp_list_pluck( KCRM_Customer::jobs_for( $customer->id ), 'id' ) ) );
		if ( ! empty( $customer->parent_customer_id ) ) {
			$customer_ids[] = (int) $customer->parent_customer_id;
		}

		$cutoff   = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -' . self::RECENT_DAYS . ' days' ) );
		$packages = array();
		foreach ( KCRM_Pkg_Package::for_customers( $customer_ids ) as $package ) {
			if ( (int) $package->company_id !== (int) $invoice->company_id ) {
				continue;
			}

			if ( KCRM_Pkg_Package::STATUS_ACTIVE === $package->status ) {
				$packages[] = $package;
				continue;
			}

			if ( in_array( $package->status, array( KCRM_Pkg_Package::STATUS_EXHAUSTED, KCRM_Pkg_Package::STATUS_EXPIRED ), true ) ) {
				// An hours package can be exhausted with no period_end -- fall back to when it was last updated.
				$ended = ! empty( $package->period_end ) ? $package->period_end : substr( (string) $package->updated_at, 0, 10 );
				if ( $ended >= $cutoff ) {
					$packages[] = $package;
				}
			}
		}
		return $packages;
	}

	/** "Website Care (Jan 1, 2026 – Dec 31, 2026)", or just the service name when there are no dates. */
	private static function describe( $package ) {
		$service = $package->service_id ? KCRM_Service::find( $package->service_id ) : null;
		/* translators: %d: package id. */
		$name = $service ? $service->name : sprintf( __( 'Package #%d', 'karks-crm-packages' ), $package->id );

		$format = get_option( 'date_format' );
		$start  = $package->period_start ? date_i18n( $format, strtotime( $package->period_start ) ) : '';
		$end    = $package->period_end ? date_i18n( $format, strtotime( $package->period_end ) ) : '';
		$dates = implode( ' – ', array_filter( array( $start, $end ) ) );
		return '' === $dates ? $name : $name . ' (' . $dates . ')';
	}
}
