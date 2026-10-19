<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Gives plain <a> tags that point at a cloaked URL the link's own rel and target settings.
class KATINA_Content_Links {

    private static $cache = array();

    public static function init() {
        add_filter( 'the_content', array( __CLASS__, 'filter' ), 12 );
        add_filter( 'widget_text', array( __CLASS__, 'filter' ), 12 );
    }

    public static function filter( $content ) {
        if ( ! is_string( $content ) || false === stripos( $content, '<a' ) || get_option( 'katina_content_link_attributes', 'yes' ) !== 'yes' ) {
            return $content;
        }

        $tags = new WP_HTML_Tag_Processor( $content );
        while ( $tags->next_tag( 'a' ) ) {
            $href = $tags->get_attribute( 'href' );
            if ( ! is_string( $href ) || '' === $href ) {
                continue;
            }

            $link = self::resolve( $href );
            if ( ! $link ) {
                continue;
            }

            $rel = preg_split( '/\s+/', strtolower( trim( (string) $tags->get_attribute( 'rel' ) ) ), -1, PREG_SPLIT_NO_EMPTY );
            $rel = array_merge( $rel, preg_split( '/\s+/', $link->get_rel_tags(), -1, PREG_SPLIT_NO_EMPTY ) );

            if ( null === $tags->get_attribute( 'target' ) && $link->opens_new_window() ) {
                $tags->set_attribute( 'target', '_blank' );
            }
            if ( '_blank' === $tags->get_attribute( 'target' ) ) {
                $rel[] = 'noopener';
            }
            if ( in_array( 'nofollow', $rel, true ) ) {
                $rel = array_diff( $rel, array( 'follow' ) );
            }
            if ( KATINA_Link::sponsored_disabled() ) {
                $rel = array_diff( $rel, array( 'sponsored' ) );
            }

            $rel = array_unique( $rel );
            if ( $rel ) {
                $tags->set_attribute( 'rel', implode( ' ', $rel ) );
            } else {
                $tags->remove_attribute( 'rel' );
            }
        }

        return $tags->get_updated_html();
    }

    private static function resolve( $href ) {
        $href = html_entity_decode( $href );
        if ( ! array_key_exists( $href, self::$cache ) ) {
            $id = KATINA_ThirstyAffiliates_Compat::link_id_from_url( $href );
            self::$cache[ $href ] = $id ? new KATINA_Link( $id ) : null;
        }
        return self::$cache[ $href ];
    }
}
