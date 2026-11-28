<?php
/**
 * Visitor Gate: শক্তিশালী VPN/Proxy ব্লকার
 * File: inc/visitor-gate.php
 *
 * কাজ: পেজ রেন্ডারের আগেই সার্ভারে ভিজিটর যাচাই করে। VPN/Proxy হলে 403 + ডিটেইল
 * পপআপ পেজ দেখায়, আসল ওয়েবসাইট লোডই হয় না। বট ব্লক করা হয় না।
 *
 * wp-config.php এর ঐচ্ছিক কনস্ট্যান্ট:
 *   define( 'BDNEWS_VPN_STRICT', false );  // নরম মোড (ডিফল্ট কড়া: hosting/datacenter IP-ও ব্লক)
 *   define( 'BDNEWS_GATE', false );        // পুরো গেট বন্ধ করতে
 *
 * ফিল্টার:
 *   bd_news_ip_whitelist  : বিশ্বস্ত IP-র তালিকা (ব্লক হবে না)
 *   bd_news_vpn_keywords  : VPN/হোস্টিং কোম্পানির নামের তালিকা
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( defined( 'BDNEWS_GATE' ) && ! BDNEWS_GATE ) {
    return;
}

// ---------- ১. দ্বিতীয় VPN ডিটেকশন সোর্স: ipapi.is (HTTPS) ----------
if ( ! function_exists( 'bd_news_ipapi_is' ) ) {
    function bd_news_ipapi_is( $ip ) {
        if ( ! bd_news_geo_budget_ok() ) {
            return null;
        }
        $res = wp_remote_get( 'https://api.ipapi.is/?q=' . rawurlencode( $ip ), array( 'timeout' => 2 ) );
        if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
            return null;
        }
        $d = json_decode( wp_remote_retrieve_body( $res ), true );
        if ( ! is_array( $d ) ) {
            return null;
        }
        return array(
            'vpn'        => ! empty( $d['is_vpn'] ),
            'proxy'      => ! empty( $d['is_proxy'] ),
            'tor'        => ! empty( $d['is_tor'] ),
            'datacenter' => ! empty( $d['is_datacenter'] ),
        );
    }
}

// ---------- ২. স্কোর সিস্টেম: একাধিক সংকেত মিলিয়ে VPN ধরা ----------
if ( ! function_exists( 'bd_news_apply_vpn_heuristics' ) ) {
    function bd_news_apply_vpn_heuristics( $ip, array $geo ) {
        $strict    = ! defined( 'BDNEWS_VPN_STRICT' ) || BDNEWS_VPN_STRICT;
        $threshold = $strict ? 2 : 3;
        $score     = 0;
        $reasons   = array();

        // সংকেত ১: প্রথম API-র proxy/hosting ফ্ল্যাগ
        if ( ! empty( $geo['is_vpn'] ) ) {
            $score    += 2;
            $reasons[] = 'Proxy / Hosting flag';
        }

        // সংকেত ২: ISP বা ASN নামে পরিচিত VPN/হোস্টিং কোম্পানি
        $haystack = strtolower( ( $geo['isp'] ?? '' ) . ' ' . ( $geo['server'] ?? '' ) );
        $keywords = apply_filters( 'bd_news_vpn_keywords', array(
            'vpn', 'proxy', 'nordvpn', 'expressvpn', 'surfshark', 'proton', 'mullvad', 'cyberghost',
            'windscribe', 'private internet', 'tunnelbear', 'hide.me', 'ipvanish', 'purevpn',
            'hotspot shield', 'm247', 'datacamp', 'cdn77', 'leaseweb', 'choopa', 'vultr',
            'digitalocean', 'linode', 'hetzner', 'ovh', 'amazon', 'google cloud', 'microsoft azure',
            'oracle cloud', 'contabo', 'hostinger', 'colocrossing', 'quadranet', 'tor exit',
        ) );
        foreach ( $keywords as $kw ) {
            if ( '' !== $kw && false !== strpos( $haystack, $kw ) ) {
                $score    += 2;
                $reasons[] = 'Known VPN/Hosting network (' . $kw . ')';
                break;
            }
        }

        // সংকেত ৩: দ্বিতীয় API (শুধু যখন এখনো ধরা পড়েনি)
        if ( $score < $threshold ) {
            $ext = bd_news_ipapi_is( $ip );
            if ( ! $ext ) {
                $geo['partial'] = true; // দ্বিতীয় চেক হয়নি
            }
            if ( $ext ) {
                if ( $ext['vpn'] || $ext['proxy'] || $ext['tor'] ) {
                    $score    += 3;
                    $reasons[] = $ext['tor'] ? 'Tor network' : 'VPN / Proxy database';
                } elseif ( $ext['datacenter'] ) {
                    $score    += 2;
                    $reasons[] = 'Datacenter IP';
                }
            }
        }

        $geo['is_vpn']      = $score >= $threshold;
        $geo['vpn_reasons'] = $reasons;
        return $geo;
    }
}

// ---------- ৩. একটাই লুকআপ (গেট, হেডার AJAX ও IP Checker তিনজনেই ব্যবহার করে) ----------
// ক্রম: ডাটাবেজ (ক্লিন ৭ দিন / VPN ৩০ দিন) → API। সফল হলে geo array, ব্যর্থ হলে null
if ( ! function_exists( 'bd_news_lookup_visitor' ) ) {
    function bd_news_lookup_visitor( $ip ) {
        $geo = bd_news_ip_cache_get( $ip );
        if ( $geo ) {
            return $geo;
        }

        // API সম্প্রতি ব্যর্থ হয়ে থাকলে ৫ মিনিট আবার চেষ্টা নয়
        $fail_key = 'bdnews_geo_fail_' . md5( $ip );
        if ( get_transient( $fail_key ) ) {
            return null;
        }

        $geo = bd_news_fetch_geo( $ip );
        if ( ! $geo ) {
            set_transient( $fail_key, 1, 5 * MINUTE_IN_SECONDS );
            return null;
        }

        $geo = bd_news_apply_vpn_heuristics( $ip, $geo );
        bd_news_ip_cache_set( $ip, $geo );
        return $geo;
    }
}

// ---------- ৪. ব্লক পেজ (ডিটেইলসহ পপআপ) ----------
if ( ! function_exists( 'bd_news_gate_render' ) ) {
    function bd_news_gate_render( array $ctx ) {
        nocache_headers();
        status_header( 403 );
        header( 'Content-Type: text/html; charset=utf-8' );
        header( 'X-Robots-Tag: noindex, nofollow' );

        $location = implode( ', ', array_filter( array(
            $ctx['city'] ?? '',
            $ctx['region'] ?? '',
            $ctx['country'] ?? '',
        ), function ( $v ) {
            return '' !== $v && 'Unknown' !== $v;
        } ) );

        $rows = array(
            'Your IP'  => $ctx['ip'] ?? '',
            'ISP'      => $ctx['isp'] ?? '',
            'Location' => $location,
            'Timezone' => $ctx['timezone'] ?? '',
            'Server'   => $ctx['server'] ?? '',
            'Reason'   => $ctx['reason'] ?? '',
        );
        ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>VPN / Proxy Detected</title>
</head>
<body style="margin:0;">
<div style="position:fixed;inset:0;background:rgba(15,23,42,.97);display:flex;align-items:center;justify-content:center;padding:20px;box-sizing:border-box;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
  <div style="background:#fff;width:100%;max-width:480px;padding:30px;border-radius:12px;text-align:center;box-shadow:0 20px 25px -5px rgba(0,0,0,.5);border-top:6px solid #dc2626;box-sizing:border-box;">
    <div style="font-size:50px;margin-bottom:10px;line-height:1;">🛡️</div>
    <h2 style="color:#0f172a;margin:0 0 10px;font-size:22px;">VPN / Proxy Detected!</h2>
    <p style="color:#475569;font-size:14px;line-height:1.6;margin:0 0 20px;">Your VPN / Proxy is active. This website cannot be opened until you disconnect it. Turn it off and this page will open automatically.</p>
    <div style="background:#f8fafc;padding:12px 16px;border-radius:6px;font-size:13px;color:#334155;margin-bottom:20px;text-align:left;border:1px solid #e2e8f0;line-height:1.8;word-break:break-word;">
      <?php foreach ( $rows as $label => $value ) : if ( '' === (string) $value ) { continue; } ?>
        <div><strong><?php echo esc_html( $label ); ?>:</strong> <?php echo esc_html( $value ); ?></div>
      <?php endforeach; ?>
      <div><strong>Status:</strong> <span style="color:#dc2626;font-weight:bold;">Access Restricted</span></div>
    </div>
    <button onclick="location.reload();" style="background:#2563eb;color:#fff;border:none;padding:12px 24px;font-size:14px;font-weight:bold;border-radius:6px;cursor:pointer;width:100%;">🔄 I Disconnected VPN, Refresh</button>
    <p style="color:#94a3b8;font-size:12px;margin:12px 0 0;">Checking again automatically every 10 seconds...</p>
    <script>setTimeout(function(){ location.reload(); }, 10000);</script>
  </div>
</div>
</body>
</html>
        <?php
        exit;
    }
}

// ---------- ৫. মূল গেট ----------
add_action( 'template_redirect', 'bd_news_visitor_gate', 0 );
function bd_news_visitor_gate() {
    // অন্য স্ক্রিপ্টের (যেমন ads-checker) জন্য ডিফল্ট গ্লোবাল
    $GLOBALS['is_bot']         = false;
    $GLOBALS['is_good_bot']    = false;
    $GLOBALS['is_preview_bot'] = false;
    $GLOBALS['is_vpn']         = false;

    if ( is_admin() || is_customize_preview() || is_robots() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
        return;
    }

    // ক্যাশ প্লাগিন/সার্ভারকে বলা: এই পেজ ক্যাশ করো না, যাতে গেট প্রতিটি রিকোয়েস্টে চলে।
    // বন্ধ করতে wp-config.php তে: define( 'BDNEWS_ALLOW_PAGE_CACHE', true );
    if ( ! defined( 'BDNEWS_ALLOW_PAGE_CACHE' ) || ! BDNEWS_ALLOW_PAGE_CACHE ) {
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );   // WP Rocket, W3 Total Cache, WP Super Cache ইত্যাদি
        }
        do_action( 'litespeed_control_set_nocache', 'visitor gate' ); // LiteSpeed Cache
        nocache_headers();                       // Varnish/Nginx/CDN-এর জন্য Cache-Control হেডার
    }

    // অ্যাডমিন নিজেকে লক করবে না
    if ( current_user_can( 'manage_options' ) ) {
        return;
    }

    // বট শনাক্ত করে গ্লোবাল সেট করা হয়, কিন্তু কোনো বট ব্লক হয় না।
    // বটদের VPN চেকও হয় না (নইলে Googlebot-এর মতো ডেটাসেন্টার IP ভুলে VPN ধরা পড়ত)।
    if ( function_exists( 'bd_news_check_bot_status' ) ) {
        $bot = bd_news_check_bot_status();
        $GLOBALS['is_bot']         = ! empty( $bot['is_bot'] );
        $GLOBALS['is_good_bot']    = ! empty( $bot['is_good_bot'] );
        $GLOBALS['is_preview_bot'] = ! empty( $bot['is_preview_bot'] );

        if ( $GLOBALS['is_bot'] || $GLOBALS['is_good_bot'] || $GLOBALS['is_preview_bot'] ) {
            return;
        }
    }

    // IP Checker পেজ VPN ইউজারও দেখতে পারবে
    if ( function_exists( 'bd_news_is_ip_checker_page' ) && bd_news_is_ip_checker_page() ) {
        return;
    }

    $ip = function_exists( 'bd_news_get_visitor_ip' ) ? bd_news_get_visitor_ip() : '';
    if ( '' === $ip ) {
        return;
    }
    $GLOBALS['visitor_ip'] = $ip;

    // বিশ্বস্ত IP: add_filter( 'bd_news_ip_whitelist', function () { return array( '1.2.3.4' ); } );
    if ( in_array( $ip, (array) apply_filters( 'bd_news_ip_whitelist', array() ), true ) ) {
        return;
    }

    $geo = bd_news_lookup_visitor( $ip );
    if ( ! is_array( $geo ) ) {
        return; // API ব্যর্থ হলে সাইট সবার জন্য বন্ধ না করে ঢুকতে দেয় (fail-open)
    }

    $GLOBALS['is_vpn'] = ! empty( $geo['is_vpn'] );

    if ( $GLOBALS['is_vpn'] ) {
        bd_news_gate_render( array(
            'ip'       => $ip,
            'isp'      => $geo['isp'] ?? '',
            'city'     => $geo['city'] ?? '',
            'region'   => $geo['region'] ?? '',
            'country'  => $geo['country'] ?? '',
            'timezone' => $geo['timezone'] ?? '',
            'server'   => $geo['server'] ?? '',
            'reason'   => implode( ', ', (array) ( $geo['vpn_reasons'] ?? array() ) ),
        ) );
    }
}