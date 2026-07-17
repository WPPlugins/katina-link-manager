<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class KATINA_Link_Health {

    const META_STATUS     = '_katina_health_status';
    const META_HTTP_CODE  = '_katina_health_http_code';
    const META_CHECKED_AT = '_katina_health_checked_at';
    const META_ERROR      = '_katina_health_error';
    const CRON_HOOK       = 'katina_health_check_cron';
    const RECHECK_HOOK    = 'katina_health_recheck_drain';
    const BATCH_SIZE      = 20;

    public static function init() {
        if ( ! self::is_enabled() ) {
            return;
        }
        add_action( self::CRON_HOOK, array( __CLASS__, 'run_batch_check' ) );
        add_action( self::RECHECK_HOOK, array( __CLASS__, 'drain_recheck_queue' ) );
    }

    public static function is_enabled() {
        return get_option( 'katina_enable_link_health', 'no' ) === 'yes';
    }

    public static function schedule() {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time(), 'twicedaily', self::CRON_HOOK );
        }
    }

    public static function unschedule() {
        $timestamp = wp_next_scheduled( self::CRON_HOOK );
        if ( $timestamp ) {
            wp_unschedule_event( $timestamp, self::CRON_HOOK );
        }
    }

    public static function run_batch_check() {
        global $wpdb;

        $cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );

        $post_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID
            FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} pm
                ON pm.post_id = p.ID AND pm.meta_key = %s
            WHERE p.post_type = 'katina_link'
              AND p.post_status = 'publish'
              AND ( pm.meta_value IS NULL OR pm.meta_value < %s )
            ORDER BY pm.meta_value ASC
            LIMIT %d",
            self::META_CHECKED_AT,
            $cutoff,
            self::BATCH_SIZE
        ) );

        foreach ( $post_ids as $post_id ) {
            self::check_link( (int) $post_id );
        }
    }

    public static function check_link( $post_id ) {
        $link = new KATINA_Link( $post_id );
        $url  = $link->get_destination_url();

        if ( ! $url ) {
            update_post_meta( $post_id, self::META_STATUS, 'no_url' );
            update_post_meta( $post_id, self::META_HTTP_CODE, '' );
            update_post_meta( $post_id, self::META_CHECKED_AT, gmdate( 'Y-m-d H:i:s' ) );
            update_post_meta( $post_id, self::META_ERROR, '' );
            return;
        }

        // SSRF guards: scheme allowlist + private/reserved IP block.
        if ( ! KATINA_Link::is_safe_destination( $url ) || ! self::is_safe_outbound_host( $url ) ) {
            update_post_meta( $post_id, self::META_STATUS, 'error' );
            update_post_meta( $post_id, self::META_HTTP_CODE, '' );
            update_post_meta( $post_id, self::META_CHECKED_AT, gmdate( 'Y-m-d H:i:s' ) );
            update_post_meta( $post_id, self::META_ERROR, 'Refused: unsafe destination scheme or private IP' );
            return;
        }

        $args = array(
            'timeout'             => 15,
            'sslverify'           => true,
            'reject_unsafe_urls'  => true,
            'user-agent'          => 'Katina Link Manager Health Checker (WordPress)',
            'redirection'         => 5,
        );

        $response = wp_remote_head( $url, $args );
        $code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

        // Many CDNs, tracking redirectors, and SaaS hosts return 4xx/405 for HEAD
        // while serving 200 on GET. Fall back to GET so we don't flag them broken.
        if ( is_wp_error( $response ) || ( $code >= 400 && $code < 500 ) ) {
            $get_response = wp_remote_get( $url, $args );
            if ( ! is_wp_error( $get_response ) ) {
                $response = $get_response;
                $code     = (int) wp_remote_retrieve_response_code( $get_response );
            }
        }

        // A 4xx that looks like bot-protection or a method/auth refusal (Cloudflare,
        // Akamai, tracking redirectors, SaaS hosts) usually means the destination is
        // alive but rejects a bare HTTP client — not a broken link. Retry once with
        // browser-style headers before classifying. If it still refuses us, downgrade
        // to 'unknown' rather than 'broken': a real visitor with a browser session
        // typically passes where an automated client cannot. Only 404/410 are treated
        // as genuinely dead.
        $bot_block_codes = array( 400, 401, 403, 405, 406, 429 );
        if ( in_array( $code, $bot_block_codes, true ) ) {
            $browser_args = array(
                'timeout'             => 15,
                'sslverify'           => true,
                'reject_unsafe_urls'  => true,
                'redirection'         => 5,
                'user-agent'          => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
                'headers'             => array(
                    'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'en-US,en;q=0.9',
                    'Sec-Fetch-Dest'  => 'document',
                    'Sec-Fetch-Mode'  => 'navigate',
                    'Sec-Fetch-Site'  => 'none',
                ),
            );
            $browser_response = wp_remote_get( $url, $browser_args );
            if ( ! is_wp_error( $browser_response ) ) {
                $browser_code = (int) wp_remote_retrieve_response_code( $browser_response );
                if ( $browser_code < 400 || 404 === $browser_code || 410 === $browser_code ) {
                    // Either it resolved, or it's genuinely dead (404/410) even for a
                    // browser — let it fall through to normal classification.
                    $response = $browser_response;
                    $code     = $browser_code;
                } elseif ( in_array( $browser_code, $bot_block_codes, true ) ) {
                    // Still refused with a realistic browser profile — treat as
                    // indeterminate rather than broken; humans typically get through.
                    update_post_meta( $post_id, self::META_STATUS, 'unknown' );
                    update_post_meta( $post_id, self::META_HTTP_CODE, $browser_code );
                    update_post_meta( $post_id, self::META_CHECKED_AT, gmdate( 'Y-m-d H:i:s' ) );
                    update_post_meta( $post_id, self::META_ERROR, 'Blocked by bot protection or method/auth refusal (browser UA also refused)' );
                    return;
                }
            }
        }

        if ( is_wp_error( $response ) ) {
            update_post_meta( $post_id, self::META_STATUS, 'error' );
            update_post_meta( $post_id, self::META_HTTP_CODE, '' );
            update_post_meta( $post_id, self::META_CHECKED_AT, gmdate( 'Y-m-d H:i:s' ) );
            update_post_meta( $post_id, self::META_ERROR, $response->get_error_message() );
            return;
        }

        $status = self::code_to_status( $code );

        update_post_meta( $post_id, self::META_STATUS, $status );
        update_post_meta( $post_id, self::META_HTTP_CODE, $code );
        update_post_meta( $post_id, self::META_CHECKED_AT, gmdate( 'Y-m-d H:i:s' ) );
        update_post_meta( $post_id, self::META_ERROR, '' );
    }

    /**
     * Reject destinations that resolve to private/reserved/loopback IPs to
     * prevent SSRF against internal services and cloud metadata endpoints
     * (e.g. 169.254.169.254 on AWS).
     */
    private static function is_safe_outbound_host( $url ) {
        $host = wp_parse_url( $url, PHP_URL_HOST );
        if ( ! $host ) {
            return false;
        }

        // Resolve and reject if any A/AAAA points to a private/reserved range.
        $ips = array();
        $a   = @gethostbynamel( $host );
        if ( is_array( $a ) ) {
            $ips = array_merge( $ips, $a );
        }
        $records = @dns_get_record( $host, DNS_AAAA );
        if ( is_array( $records ) ) {
            foreach ( $records as $r ) {
                if ( ! empty( $r['ipv6'] ) ) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if ( empty( $ips ) ) {
            // Hostname doesn't resolve — treat as unsafe (will be marked error).
            return false;
        }
        foreach ( $ips as $ip ) {
            if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
                return false;
            }
        }
        return true;
    }

    private static function code_to_status( $code ) {
        if ( $code >= 200 && $code < 400 ) {
            return 'healthy';
        }
        // Only 404 (Not Found) and 410 (Gone) reliably indicate a dead link.
        if ( 404 === $code || 410 === $code ) {
            return 'broken';
        }
        // Other 4xx (400/401/403/405/406/429) are almost always auth or anti-bot
        // refusals from a live destination, not a dead link. Flag for manual review
        // rather than crying broken.
        if ( $code >= 400 && $code < 500 ) {
            return 'unknown';
        }
        if ( $code >= 500 ) {
            return 'server_error';
        }
        return 'unknown';
    }

    /**
     * Schedule a full recheck of every link to run in the background.
     * Returns the number of links queued.
     *
     * Implementation: invalidate all checked-at timestamps so the existing
     * batch query picks every link up, then schedule a single drain event
     * that chains itself until the queue is empty. Avoids the multi-minute
     * synchronous request the old check_all_now() used to produce.
     */
    public static function queue_recheck_all() {
        global $wpdb;

        $count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type=%s AND post_status=%s",
            'katina_link',
            'publish'
        ) );

        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->postmeta} SET meta_value = %s
             WHERE meta_key = %s AND post_id IN (
                SELECT ID FROM {$wpdb->posts} WHERE post_type=%s AND post_status=%s
             )",
            '1970-01-01 00:00:00',
            self::META_CHECKED_AT,
            'katina_link',
            'publish'
        ) );

        if ( ! wp_next_scheduled( self::RECHECK_HOOK ) ) {
            wp_schedule_single_event( time() + 5, self::RECHECK_HOOK );
        }

        return $count;
    }

    /**
     * Drain handler — runs one batch and schedules the next if work remains.
     */
    public static function drain_recheck_queue() {
        self::run_batch_check();

        global $wpdb;
        $cutoff   = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
        $remaining = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*)
             FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
             WHERE p.post_type='katina_link' AND p.post_status='publish'
               AND ( pm.meta_value IS NULL OR pm.meta_value < %s )",
            self::META_CHECKED_AT,
            $cutoff
        ) );

        if ( $remaining > 0 && ! wp_next_scheduled( self::RECHECK_HOOK ) ) {
            wp_schedule_single_event( time() + 10, self::RECHECK_HOOK );
        }
    }

    public static function get_summary() {
        global $wpdb;

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT pm.meta_value AS status, COUNT(*) AS cnt
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm
                ON pm.post_id = p.ID AND pm.meta_key = %s
            WHERE p.post_type = 'katina_link'
              AND p.post_status = 'publish'
            GROUP BY pm.meta_value",
            self::META_STATUS
        ) );

        $summary = array(
            'healthy'      => 0,
            'broken'       => 0,
            'server_error' => 0,
            'error'        => 0,
            'no_url'       => 0,
            'unknown'      => 0,
            'unchecked'    => 0,
        );

        foreach ( $rows as $row ) {
            if ( array_key_exists( $row->status, $summary ) ) {
                $summary[ $row->status ] = (int) $row->cnt;
            }
        }

        $total_published = (int) wp_count_posts( 'katina_link' )->publish;
        $checked         = array_sum( $summary ) - $summary['unchecked'];
        $summary['unchecked'] = max( 0, $total_published - $checked );

        return $summary;
    }

    public static function get_status_label( $status ) {
        $labels = array(
            'healthy'      => __( 'Healthy', 'katina-link-manager' ),
            'broken'       => __( 'Broken', 'katina-link-manager' ),
            'server_error' => __( 'Server Error', 'katina-link-manager' ),
            'error'        => __( 'Error', 'katina-link-manager' ),
            'no_url'       => __( 'No URL', 'katina-link-manager' ),
            'unknown'      => __( 'Unknown', 'katina-link-manager' ),
            'unchecked'    => __( 'Unchecked', 'katina-link-manager' ),
        );
        return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
    }

    public static function get_status_color( $status ) {
        // AA-compliant text colors on white (4.5:1 minimum)
        $colors = array(
            'healthy'      => '#137333',
            'broken'       => '#b91c1c',
            'server_error' => '#a06f00',
            'error'        => '#b91c1c',
            'no_url'       => '#646970',
            'unknown'      => '#646970',
            'unchecked'    => '#646970',
        );
        return isset( $colors[ $status ] ) ? $colors[ $status ] : '#646970';
    }

    public static function get_status_icon( $status ) {
        $icons = array(
            'healthy'      => 'dashicons-yes-alt',
            'broken'       => 'dashicons-warning',
            'server_error' => 'dashicons-warning',
            'error'        => 'dashicons-warning',
            'no_url'       => 'dashicons-editor-unlink',
            'unknown'      => 'dashicons-editor-help',
            'unchecked'    => 'dashicons-clock',
        );
        return isset( $icons[ $status ] ) ? $icons[ $status ] : 'dashicons-editor-help';
    }

    public static function render_badge( $status, $http_code = '' ) {
        $label = self::get_status_label( $status );
        $icon  = self::get_status_icon( $status );
        $extra = $http_code ? ' <small class="katina-health-badge-code">(' . esc_html( $http_code ) . ')</small>' : '';

        return sprintf(
            '<span class="katina-health-badge katina-health-%1$s"><span class="dashicons %2$s" aria-hidden="true"></span><span class="katina-health-badge-label">%3$s</span></span>%4$s',
            esc_attr( $status ),
            esc_attr( $icon ),
            esc_html( $label ),
            $extra
        );
    }
}
