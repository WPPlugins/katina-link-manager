<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    return;
}

class KATINA_CLI {

    public static function register() {
        WP_CLI::add_command( 'katina-link-manager migrate', array( __CLASS__, 'migrate' ) );
        WP_CLI::add_command( 'katina-link-manager trash', array( __CLASS__, 'trash' ) );
        WP_CLI::add_command( 'katina-link-manager untrash', array( __CLASS__, 'untrash' ) );
    }

    /**
     * Send one or more Katina Link Manager links to the trash.
     *
     * Works around WP-CLI's `wp post delete` refusing to trash custom post
     * types without `--force`.
     *
     * ## OPTIONS
     *
     * <id>...
     * : One or more katina_link post IDs.
     *
     * ## EXAMPLES
     *
     *     wp katina-link-manager trash 12345
     *     wp katina-link-manager trash 12345 67890
     */
    public static function trash( $args, $assoc_args ) {
        foreach ( $args as $id ) {
            $id   = (int) $id;
            $post = get_post( $id );

            if ( ! $post || 'katina_link' !== $post->post_type ) {
                WP_CLI::warning( "Skipping {$id}: not an katina_link." );
                continue;
            }
            if ( 'trash' === $post->post_status ) {
                WP_CLI::log( "Already in trash: {$id}." );
                continue;
            }
            if ( wp_trash_post( $id ) ) {
                WP_CLI::success( "Trashed {$id} ({$post->post_title})." );
            } else {
                WP_CLI::warning( "Failed to trash {$id}." );
            }
        }
    }

    /**
     * Restore one or more trashed Katina Link Manager links.
     *
     * ## OPTIONS
     *
     * <id>...
     * : One or more katina_link post IDs.
     *
     * ## EXAMPLES
     *
     *     wp katina-link-manager untrash 12345
     */
    public static function untrash( $args, $assoc_args ) {
        foreach ( $args as $id ) {
            $id   = (int) $id;
            $post = get_post( $id );

            if ( ! $post || 'katina_link' !== $post->post_type ) {
                WP_CLI::warning( "Skipping {$id}: not an katina_link." );
                continue;
            }
            if ( 'trash' !== $post->post_status ) {
                WP_CLI::log( "Not in trash: {$id}." );
                continue;
            }
            if ( wp_untrash_post( $id ) ) {
                WP_CLI::success( "Restored {$id} ({$post->post_title})." );
            } else {
                WP_CLI::warning( "Failed to restore {$id}." );
            }
        }
    }

    /**
     * Re-run a migration from a competitor plugin. Safe to run repeatedly:
     * only clicks older than any existing click for each target link are imported.
     *
     * ## OPTIONS
     *
     * <source>
     * : Source plugin slug. One of: thirstyaffiliates, prettylinks, linkcentral, easyaffiliatelinks.
     *
     * ## EXAMPLES
     *
     *     wp katina-link-manager migrate thirstyaffiliates
     */
    public static function migrate( $args, $assoc_args ) {
        $map = array(
            'thirstyaffiliates'  => 'KATINA_Migrator_ThirstyAffiliates',
            'prettylinks'        => 'KATINA_Migrator_PrettyLinks',
            'linkcentral'        => 'KATINA_Migrator_LinkCentral',
            'easyaffiliatelinks' => 'KATINA_Migrator_EasyAffiliateLinks',
        );

        $source = isset( $args[0] ) ? strtolower( $args[0] ) : '';
        if ( ! isset( $map[ $source ] ) ) {
            WP_CLI::error( 'Unknown source. Use one of: ' . implode( ', ', array_keys( $map ) ) );
        }

        $class = $map[ $source ];
        if ( ! $class::is_available() ) {
            WP_CLI::error( "No {$source} data found on this site." );
        }

        WP_CLI::log( "Running {$class}::run()..." );
        $migrator = new $class();
        $results  = $migrator->run();

        WP_CLI::success( sprintf(
            'Imported %d links, %d categories, %d clicks. Skipped: %d. Errors: %d.',
            $results['links'],
            $results['categories'],
            $results['clicks'],
            $results['skipped'],
            $results['errors']
        ) );
    }
}

KATINA_CLI::register();
