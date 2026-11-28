<?php
/**
 * Visitor Tracker & Geolocation Logic (ডেটা আনার ইঞ্জিন)
 * File: inc/visitor-tracker-logic.php
 *
 * এই ফাইল: IP বের করা, Geo API কল, লোকাল VPN ডাটাবেজ, হেডারের AJAX।
 * VPN ধরার স্কোর ও ব্লক করার কাজ: inc/visitor-gate.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// ---------- ১. IP ক্যাশ টেবিল (অটোমেটিক তৈরি) ----------
// ক্লিন IP ৭ দিন, VPN IP ৩০ দিন ডাটাবেজে থাকে। এর মধ্যে আবার এলে API কল লাগে না।
// গোপনীয়তার জন্য আসল IP রাখা হয় না, শুধু salt-যুক্ত হ্যাশ রাখা হয়।
if ( ! function_exists( 'bd_news_init_ip_cache_table' ) ) {
    function bd_news_init_ip_cache_table() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'bdnews_ip_cache';

        if ( get_option( 'bdnews_ip_cache_db_version' ) !== '1.0' ) {
            $charset_collate = $wpdb->get_charset_collate();
            $sql = "CREATE TABLE $table_name (
                ip_hash char(64) NOT NULL,
                country varchar(100) NOT NULL DEFAULT 'Unknown',
                region varchar(100) NOT NULL DEFAULT 'Unknown',
                city varchar(100) NOT NULL DEFAULT 'Unknown',
                isp varchar(150) NOT NULL DEFAULT 'Unknown',
                server varchar(150) NOT NULL DEFAULT 'Unknown',
                timezone varchar(64) NOT NULL DEFAULT 'Asia/Dhaka',
                is_vpn tinyint(1) NOT NULL DEFAULT 0,
                reasons text NULL,
                checked_at datetime NOT NULL,
                expires_at datetime NOT NULL,
                PRIMARY KEY  (ip_hash),
                KEY expires_at (expires_at)
            ) $charset_collate;";

            require_once( constant( 'ABSPATH' ) . 'wp-admin/includes/upgrade.php' );
            dbDelta( $sql );
            update_option( 'bdnews_ip_cache_db_version', '1.0' );
        }
    }
}
bd_news_init_ip_cache_table();

// ---------- ২. মেয়াদ শেষ রেকর্ড প্রতিদিন মোছা ----------
if ( ! function_exists( 'bd_news_ip_cache_cleanup' ) ) {
    function bd_news_ip_cache_cleanup() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'bdnews_ip_cache';
        $wpdb->query( $wpdb->prepare( "DELETE FROM $table_name WHERE expires_at < %s LIMIT 5000", gmdate( 'Y-m-d H:i:s' ) ) );
    }
}
add_action( 'bdnews_vpn_cleanup_event', 'bd_news_ip_cache_cleanup' );
if ( ! wp_next_scheduled( 'bdnews_vpn_cleanup_event' ) ) {
    wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'bdnews_vpn_cleanup_event' );
}

// ---------- ৩. IP হ্যাশ ও ডাটাবেজে সেভ ----------
if ( ! function_exists( 'bd_news_ip_hash' ) ) {
    function bd_news_ip_hash( $ip ) {
        return hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
    }
}

if ( ! function_exists( 'bd_news_ip_cache_set' ) ) {
    function bd_news_ip_cache_set( $ip, array $geo ) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'bdnews_ip_cache';
        $is_vpn     = ! empty( $geo['is_vpn'] );

        if ( ! empty( $geo['partial'] ) ) {
            // দ্বিতীয় API চেক হয়নি, তাই ফলাফল অসম্পূর্ণ: মাত্র ১ ঘণ্টা রাখা হয়
            $ttl = HOUR_IN_SECONDS;
        } elseif ( $is_vpn ) {
            $ttl = (int) apply_filters( 'bd_news_vpn_ip_ttl', 30 * DAY_IN_SECONDS );
        } else {
            $ttl = (int) apply_filters( 'bd_news_clean_ip_ttl', 7 * DAY_IN_SECONDS );
        }

        $now = time();
        $wpdb->replace(
            $table_name,
            array(
                'ip_hash'    => bd_news_ip_hash( $ip ),
                'country'    => (string) ( $geo['country'] ?? 'Unknown' ),
                'region'     => (string) ( $geo['region'] ?? 'Unknown' ),
                'city'       => (string) ( $geo['city'] ?? 'Unknown' ),
                'isp'        => (string) ( $geo['isp'] ?? 'Unknown' ),
                'server'     => (string) ( $geo['server'] ?? 'Unknown' ),
                'timezone'   => (string) ( $geo['timezone'] ?? 'Asia/Dhaka' ),
                'is_vpn'     => $is_vpn ? 1 : 0,
                'reasons'    => wp_json_encode( array_values( (array) ( $geo['vpn_reasons'] ?? array() ) ) ),
                'checked_at' => gmdate( 'Y-m-d H:i:s', $now ),
                'expires_at' => gmdate( 'Y-m-d H:i:s', $now + $ttl ),
            ),
            array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
        );
    }
}

// ---------- ৪. ডাটাবেজে (মেয়াদ থাকা) IP আছে কিনা ----------
if ( ! function_exists( 'bd_news_ip_cache_get' ) ) {
    function bd_news_ip_cache_get( $ip ) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'bdnews_ip_cache';

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM $table_name WHERE ip_hash = %s AND expires_at > %s LIMIT 1",
                bd_news_ip_hash( $ip ),
                gmdate( 'Y-m-d H:i:s' )
            ),
            ARRAY_A
        );

        if ( ! $row ) {
            return null;
        }

        $reasons = json_decode( (string) $row['reasons'], true );

        return array(
            'country'     => $row['country'],
            'region'      => $row['region'],
            'city'        => $row['city'],
            'isp'         => $row['isp'],
            'server'      => $row['server'],
            'timezone'    => $row['timezone'],
            'is_vpn'      => (bool) $row['is_vpn'],
            'vpn_reasons' => is_array( $reasons ) ? $reasons : array(),
        );
    }
}

// ---------- ৫. API কলের সীমা (প্রতি মিনিটে সর্বোচ্চ ৪০) ----------
if ( ! function_exists( 'bd_news_geo_budget_ok' ) ) {
    function bd_news_geo_budget_ok() {
        $limit  = 40;
        $bucket = get_transient( 'bdnews_geo_calls' );
        if ( ! is_array( $bucket ) || ( time() - (int) $bucket['t'] ) > 60 ) {
            $bucket = array( 'n' => 0, 't' => time() );
        }
        if ( $bucket['n'] >= $limit ) {
            return false;
        }
        $bucket['n']++;
        set_transient( 'bdnews_geo_calls', $bucket, 120 );
        return true;
    }
}

// ---------- ৬. ভিজিটরের IP ----------
if ( ! function_exists( 'bd_news_get_visitor_ip' ) ) {
    function bd_news_get_visitor_ip() {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( $_SERVER['REMOTE_ADDR'] ) : '';

        // Cloudflare-এর পেছনে থাকলে wp-config.php তে define( 'BDNEWS_BEHIND_CLOUDFLARE', true );
        if ( defined( 'BDNEWS_BEHIND_CLOUDFLARE' ) && BDNEWS_BEHIND_CLOUDFLARE && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
            $ip = trim( $_SERVER['HTTP_CF_CONNECTING_IP'] );
        }

        if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
            return '';
        }

        $is_public = (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
        if ( $is_public ) {
            return $ip;
        }

        // লোকাল ডেভেলপমেন্ট: নিজের পাবলিক IP ব্যবহার করা হয়
        $is_loopback  = in_array( $ip, array( '127.0.0.1', '::1' ), true );
        $is_local_env = function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type();

        if ( ! $is_loopback && ! $is_local_env ) {
            return '';
        }

        $public_ip = get_transient( 'bdnews_local_public_ip' );
        if ( false === $public_ip ) {
            $public_ip = '';
            $res       = wp_remote_get( 'https://api.ipify.org', array( 'timeout' => 3 ) );
            if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
                $body = trim( wp_remote_retrieve_body( $res ) );
                if ( filter_var( $body, FILTER_VALIDATE_IP ) ) {
                    $public_ip = $body;
                }
            }
            set_transient( 'bdnews_local_public_ip', $public_ip, $public_ip ? 60 : 30 );
        }
        return $public_ip;
    }
}

// ---------- ৭. ডাটা পরিষ্কার করার সাহায্যকারী ----------
if ( ! function_exists( 'bd_news_geo_text' ) ) {
    function bd_news_geo_text( $value, $fallback ) {
        $value = sanitize_text_field( (string) $value );
        return '' !== $value ? mb_substr( $value, 0, 100 ) : $fallback;
    }
}

if ( ! function_exists( 'bd_news_geo_timezone' ) ) {
    function bd_news_geo_timezone( $tz ) {
        $tz = (string) $tz;
        return in_array( $tz, timezone_identifiers_list(), true ) ? $tz : 'Asia/Dhaka';
    }
}

// ---------- ৮. Geo ডাটা আনা (সফল হলে array, ব্যর্থ হলে null) ----------
if ( ! function_exists( 'bd_news_fetch_geo' ) ) {
    function bd_news_fetch_geo( $ip ) {
        // STEP 1: ip-api.com (ফ্রি প্ল্যানে শুধু HTTP ও শুধু নন-কমার্শিয়াল ব্যবহার)
        if ( bd_news_geo_budget_ok() ) {
            $res1 = wp_remote_get(
                'http://ip-api.com/json/' . $ip . '?fields=status,country,countryCode,regionName,city,isp,org,as,timezone,proxy,hosting',
                array( 'timeout' => 2 )
            );
            if ( ! is_wp_error( $res1 ) && 200 === wp_remote_retrieve_response_code( $res1 ) ) {
                $d = json_decode( wp_remote_retrieve_body( $res1 ), true );
                if ( is_array( $d ) && isset( $d['status'] ) && 'success' === $d['status'] ) {
                    return array(
                        'country'  => bd_news_geo_text( ( $d['country'] ?? '' ) . ' (' . ( $d['countryCode'] ?? '' ) . ')', 'Unknown' ),
                        'city'     => bd_news_geo_text( $d['city'] ?? '', 'Unknown' ),
                        'region'   => bd_news_geo_text( $d['regionName'] ?? '', 'Unknown' ),
                        'isp'      => bd_news_geo_text( $d['isp'] ?? '', 'Unknown ISP' ),
                        'server'   => bd_news_geo_text( $d['as'] ?? ( $d['org'] ?? '' ), 'Unknown' ),
                        'timezone' => bd_news_geo_timezone( $d['timezone'] ?? '' ),
                        'is_vpn'   => ! empty( $d['proxy'] ) || ! empty( $d['hosting'] ),
                    );
                }
            }
        }

        // STEP 2: ipwho.is (HTTPS)
        if ( bd_news_geo_budget_ok() ) {
            $res2 = wp_remote_get( 'https://ipwho.is/' . $ip, array( 'timeout' => 2 ) );
            if ( ! is_wp_error( $res2 ) && 200 === wp_remote_retrieve_response_code( $res2 ) ) {
                $d = json_decode( wp_remote_retrieve_body( $res2 ), true );
                if ( is_array( $d ) && ! empty( $d['success'] ) ) {
                    $asn    = $d['connection']['asn'] ?? '';
                    $server = '' !== (string) $asn ? 'AS' . $asn . ' ' . ( $d['connection']['org'] ?? '' ) : ( $d['connection']['org'] ?? '' );

                    return array(
                        'country'  => bd_news_geo_text( ( $d['country'] ?? '' ) . ' (' . ( $d['country_code'] ?? '' ) . ')', 'Unknown' ),
                        'city'     => bd_news_geo_text( $d['city'] ?? '', 'Unknown' ),
                        'region'   => bd_news_geo_text( $d['region'] ?? '', 'Unknown' ),
                        'isp'      => bd_news_geo_text( $d['connection']['isp'] ?? '', 'Unknown ISP' ),
                        'server'   => bd_news_geo_text( $server, 'Unknown' ),
                        'timezone' => bd_news_geo_timezone( $d['timezone']['id'] ?? '' ),
                        'is_vpn'   => ! empty( $d['security']['proxy'] ) || ! empty( $d['security']['vpn'] ),
                    );
                }
            }
        }

        return null;
    }
}

// ---------- ৯. AJAX: হেডারের জন্য ভিজিটরের নিজের তথ্য ----------
// লুকআপ ও VPN স্কোর bd_news_lookup_visitor() (visitor-gate.php) করে, ফলে গেট আর হেডার একই ফলাফল পায়।
if ( ! function_exists( 'bd_news_ajax_visitor_info' ) ) {
    function bd_news_ajax_visitor_info() {
        nocache_headers();

        $info = array(
            'ip'       => '',
            'country'  => 'Unknown',
            'city'     => 'Unknown',
            'region'   => 'Unknown',
            'isp'      => 'Unknown',
            'server'   => 'Unknown',
            'timezone' => 'Asia/Dhaka',
            'is_vpn'   => false,
        );

        $ip = bd_news_get_visitor_ip();
        if ( '' === $ip ) {
            wp_send_json_success( $info );
        }
        $info['ip'] = $ip;

        // বট হলে API কল নয়
        if ( function_exists( 'bd_news_check_bot_status' ) ) {
            $bot = bd_news_check_bot_status();
            if ( ! empty( $bot['is_bot'] ) || ! empty( $bot['is_good_bot'] ) || ! empty( $bot['is_preview_bot'] ) ) {
                wp_send_json_success( $info );
            }
        }

        $geo = function_exists( 'bd_news_lookup_visitor' ) ? bd_news_lookup_visitor( $ip ) : null;

        if ( is_array( $geo ) ) {
            foreach ( array( 'country', 'city', 'region', 'isp', 'server', 'timezone' ) as $key ) {
                if ( isset( $geo[ $key ] ) ) {
                    $info[ $key ] = (string) $geo[ $key ];
                }
            }
            $info['is_vpn'] = ! empty( $geo['is_vpn'] );
        }

        wp_send_json_success( $info );
    }
}
add_action( 'wp_ajax_nopriv_bd_news_visitor_info', 'bd_news_ajax_visitor_info' );
add_action( 'wp_ajax_bd_news_visitor_info', 'bd_news_ajax_visitor_info' );