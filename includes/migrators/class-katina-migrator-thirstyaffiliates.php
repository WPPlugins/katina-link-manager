<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class KATINA_Migrator_ThirstyAffiliates extends KATINA_Migrator {

    public static function is_available() {
        return post_type_exists( 'thirstylink' );
    }

    public static function has_orphaned_data() {
        return self::cpt_has_posts( 'thirstylink' ) || self::table_exists( 'ta_link_clicks' );
    }

    public static function cleanup_orphaned_data() {
        return self::cleanup_generic(
            'thirstylink',
            array( 'thirstylink-category', 'thirstylink-tag' ),
            array( 'ta_link_clicks', 'ta_link_clicks_meta' ),
            // Prefix-anchored only — broad %thirsty% would delete unrelated plugin/theme options.
            array( 'ta\_%', 'tap\_%', 'thirsty%', 'thirstylink%', '\_thirsty%', 'external_updates-thirstyaffiliates%', '\_ac\_columns\_default\_thirstylink%' )
        );
    }

    public static function get_source_name() {
        return 'ThirstyAffiliates';
    }

    public static function get_source_count() {
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts}
             WHERE post_type = 'thirstylink'
             AND post_status IN ('publish', 'draft', 'private')"
        );
    }

    public function run() {
        global $wpdb;

        $posts = get_posts( array(
            'post_type'      => 'thirstylink',
            'post_status'    => array( 'publish', 'draft', 'private' ),
            'posts_per_page' => -1,
            'no_found_rows'  => true,
        ) );

        foreach ( $posts as $post ) {
            $meta = get_post_meta( $post->ID );

            $destination_url  = isset( $meta['_ta_destination_url'][0] ) ? $meta['_ta_destination_url'][0] : '';
            $redirect_type    = isset( $meta['_ta_redirect_type'][0] ) ? $meta['_ta_redirect_type'][0] : 'default';
            $nofollow         = isset( $meta['_ta_no_follow'][0] ) ? $this->normalize_bool( $meta['_ta_no_follow'][0] ) : 'default';
            $new_window       = isset( $meta['_ta_new_window'][0] ) ? $this->normalize_bool( $meta['_ta_new_window'][0] ) : 'default';
            $pass_query_str   = isset( $meta['_ta_pass_query_str'][0] ) ? $this->normalize_bool( $meta['_ta_pass_query_str'][0] ) : 'default';
            $css_classes      = isset( $meta['_ta_css_classes'][0] ) ? $meta['_ta_css_classes'][0] : '';
            $rel_tags         = isset( $meta['_ta_rel_tags'][0] ) ? $meta['_ta_rel_tags'][0] : '';

            $link_id = $this->create_link( array(
                'old_id'          => $post->ID,
                'title'           => $post->post_title,
                'slug'            => $post->post_name,
                'destination_url' => $destination_url,
                'redirect_type'   => $redirect_type,
                'nofollow'        => $nofollow,
                'sponsored'       => 'default',
                'new_window'      => $new_window,
                'css_classes'     => $css_classes,
                'pass_query_str'  => $pass_query_str,
                'rel_tags'        => $rel_tags,
            ) );

            if ( ! $link_id ) {
                continue;
            }

            $this->migrate_categories( $post->ID, $link_id );
            $this->migrate_clicks( $post->ID, $link_id );
        }

        return $this->results;
    }

    private function migrate_categories( $old_post_id, $link_id ) {
        $terms = wp_get_object_terms( $old_post_id, 'thirstylink-category', array( 'orderby' => 'parent' ) );
        if ( is_wp_error( $terms ) || empty( $terms ) ) {
            return;
        }

        $term_id_map = array();
        $new_term_ids = array();

        foreach ( $terms as $term ) {
            $parent_id = 0;
            if ( $term->parent && isset( $term_id_map[ $term->parent ] ) ) {
                $parent_id = $term_id_map[ $term->parent ];
            }

            $new_term_id = $this->map_category( $term->name, $parent_id );
            $term_id_map[ $term->term_id ] = $new_term_id;

            if ( $new_term_id ) {
                $new_term_ids[] = $new_term_id;
            }
        }

        if ( $new_term_ids ) {
            wp_set_object_terms( $link_id, $new_term_ids, 'katina_category' );
        }
    }

    private function migrate_clicks( $old_post_id, $link_id ) {
        global $wpdb;

        $clicks_table = $wpdb->prefix . 'ta_link_clicks';
        $meta_table   = $wpdb->prefix . 'ta_link_clicks_meta';

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $clicks_table ) ) !== $clicks_table ) {
            return;
        }

        $has_meta = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $meta_table ) ) === $meta_table;

        // Only import TA clicks strictly older than the earliest existing click
        // for this link, so re-running the migration never duplicates native tracking.
        $cutoff = KATINA_Clicks_DB::get_earliest_clicked_at( $link_id );

        $where_clause = 'c.link_id = %d';
        $where_args   = array( $old_post_id );

        if ( $cutoff ) {
            $where_clause .= ' AND c.date_clicked < %s';
            $where_args[]  = $cutoff;
        }

        if ( $has_meta ) {
            $sql = "SELECT c.id, c.date_clicked,
                        MAX( CASE WHEN m.meta_key = 'http_referer' THEN m.meta_value END ) AS referrer,
                        MAX( CASE WHEN m.meta_key = 'browser_device' THEN m.meta_value END ) AS user_agent
                    FROM {$clicks_table} c
                    LEFT JOIN {$meta_table} m ON m.click_id = c.id
                    WHERE {$where_clause}
                    GROUP BY c.id, c.date_clicked
                    ORDER BY c.date_clicked ASC";
        } else {
            $sql = "SELECT id, date_clicked, '' AS referrer, '' AS user_agent
                    FROM {$clicks_table} c
                    WHERE {$where_clause}
                    ORDER BY c.date_clicked ASC";
        }

        $batch_size = 1000;
        $offset     = 0;

        do {
            // $sql composes WP table names + static placeholders; LIMIT/OFFSET are internal ints.
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $query  = $sql . " LIMIT {$batch_size} OFFSET {$offset}";
            $clicks = $wpdb->get_results( $wpdb->prepare( $query, $where_args ) );
            // phpcs:enable

            if ( empty( $clicks ) ) {
                break;
            }

            $rows = array();
            foreach ( $clicks as $click ) {
                $referrer   = isset( $click->referrer ) ? (string) $click->referrer : '';
                $user_agent = isset( $click->user_agent ) ? (string) $click->user_agent : '';

                $rows[] = array(
                    'link_id'         => $link_id,
                    'clicked_at'      => $click->date_clicked,
                    'referrer'        => $referrer,
                    'country_code'    => '',
                    'user_agent_hash' => $user_agent ? md5( $user_agent ) : '',
                    'is_bot'          => $user_agent ? ( KATINA_Bot_Detector::is_bot( $user_agent ) ? 1 : 0 ) : 1,
                );
            }

            $inserted = KATINA_Clicks_DB::bulk_insert( $rows );
            if ( $inserted === false ) {
                $this->results['errors']++;
                break;
            }

            $this->results['clicks'] += count( $rows );
            $offset                   += $batch_size;
        } while ( count( $clicks ) === $batch_size );
    }
}
