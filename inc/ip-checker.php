<?php
/**
 * IP Checker টুল: যেকোনো IP-র ডিটেইল ও VPN/Proxy স্ট্যাটাস দেখায়
 * File: inc/ip-checker.php
 *
 * ব্যবহার: যেকোনো পেজে শর্টকোড [bd_ip_checker] বসাও।
 * নির্ভরতা: visitor-tracker-logic.php এবং visitor-gate.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// ---------- ১. বর্তমান পেজে শর্টকোড আছে কিনা (গেট এটা দিয়ে VPN-ইউজারকে টুল দেখতে দেয়) ----------
if ( ! function_exists( 'bd_news_is_ip_checker_page' ) ) {
    function bd_news_is_ip_checker_page() {
        if ( ! is_singular() ) {
            return false;
        }
        $post = get_post();
        return $post && has_shortcode( $post->post_content, 'bd_ip_checker' );
    }
}

// ---------- ২. AJAX হ্যান্ডলার ----------
if ( ! function_exists( 'bd_news_ajax_ip_check' ) ) {
    function bd_news_ajax_ip_check() {
        nocache_headers();

        // অপব্যবহার ঠেকাতে: প্রতি ভিজিটর প্রতি মিনিটে সর্বোচ্চ ১৫টি লুকআপ
        $my_ip  = function_exists( 'bd_news_get_visitor_ip' ) ? bd_news_get_visitor_ip() : '';
        $rl_key = 'bdnews_ipchk_' . md5( '' !== $my_ip ? $my_ip : 'x' );
        $count  = (int) get_transient( $rl_key );
        if ( $count >= 15 ) {
            wp_send_json_error( array( 'message' => 'Too many requests. Please wait a minute and try again.' ), 429 );
        }
        set_transient( $rl_key, $count + 1, MINUTE_IN_SECONDS );

        $raw = isset( $_POST['ip'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['ip'] ) ) ) : '';
        $ip  = '' === $raw ? $my_ip : $raw;

        if ( '' === $ip || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
            wp_send_json_error( array( 'message' => 'Please enter a valid IP address.' ), 400 );
        }
        if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
            wp_send_json_error( array( 'message' => 'Only public IP addresses can be checked.' ), 400 );
        }

        $geo = bd_news_lookup_visitor( $ip );
        if ( ! is_array( $geo ) ) {
            wp_send_json_error( array( 'message' => 'Lookup failed. Please try again in a few minutes.' ), 503 );
        }

        $tz         = $geo['timezone'] ?? 'Asia/Dhaka';
        $local_time = '';
        try {
            $local_time = wp_date( 'l, j F Y, g:i:s A', time(), new DateTimeZone( $tz ) );
        } catch ( Exception $e ) {
            $local_time = '';
        }

        wp_send_json_success( array(
            'ip'         => $ip,
            'is_own'     => ( $ip === $my_ip ),
            'country'    => (string) ( $geo['country'] ?? 'Unknown' ),
            'region'     => (string) ( $geo['region'] ?? 'Unknown' ),
            'city'       => (string) ( $geo['city'] ?? 'Unknown' ),
            'isp'        => (string) ( $geo['isp'] ?? 'Unknown' ),
            'server'     => (string) ( $geo['server'] ?? 'Unknown' ),
            'timezone'   => (string) $tz,
            'local_time' => $local_time,
            'is_vpn'     => ! empty( $geo['is_vpn'] ),
            'reasons'    => array_values( array_map( 'strval', (array) ( $geo['vpn_reasons'] ?? array() ) ) ),
        ) );
    }
}
add_action( 'wp_ajax_nopriv_bd_news_ip_check', 'bd_news_ajax_ip_check' );
add_action( 'wp_ajax_bd_news_ip_check', 'bd_news_ajax_ip_check' );

// ---------- ৩. শর্টকোড [bd_ip_checker] ----------
if ( ! function_exists( 'bd_news_ip_checker_shortcode' ) ) {
    function bd_news_ip_checker_shortcode() {
        static $printed = false;
        if ( $printed ) {
            return '';
        }
        $printed = true;

        $ajax_url = admin_url( 'admin-ajax.php' );

        ob_start();
        ?>
        <div id="bdn-ipc" style="max-width:640px;margin:20px auto;padding:20px;border:1px solid rgba(128,128,128,.35);border-radius:12px;box-sizing:border-box;">
            <h2 style="margin:0 0 6px;font-size:22px;">IP Checker &amp; VPN Detector</h2>
            <p style="margin:0 0 14px;font-size:14px;opacity:.75;">Check any IP address: location, ISP, timezone and whether it is a VPN / Proxy. Leave it empty to check your own IP.</p>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <input type="text" class="bdn-ipc-input" placeholder="e.g. 8.8.8.8" autocomplete="off" spellcheck="false"
                       style="flex:1;min-width:180px;padding:11px 12px;font-size:14px;border:1px solid rgba(128,128,128,.5);border-radius:6px;background:transparent;color:inherit;">
                <button type="button" class="bdn-ipc-btn"
                        style="background:#2563eb;color:#fff;border:0;padding:11px 20px;font-size:14px;font-weight:bold;border-radius:6px;cursor:pointer;">Check IP</button>
            </div>
            <div class="bdn-ipc-out" style="margin-top:16px;font-size:14px;line-height:1.8;"></div>
        </div>
        <script>
        (function () {
            'use strict';
            var AJAX = <?php echo wp_json_encode( $ajax_url ); ?>;
            var root = document.getElementById('bdn-ipc');
            if (!root) { return; }
            var input = root.querySelector('.bdn-ipc-input');
            var btn = root.querySelector('.bdn-ipc-btn');
            var out = root.querySelector('.bdn-ipc-out');
            var busy = false;

            function el(tag, css, text) {
                var n = document.createElement(tag);
                if (css) { n.style.cssText = css; }
                if (text !== undefined) { n.textContent = text; }
                return n;
            }

            function showError(msg) {
                out.textContent = '';
                out.appendChild(el('div', 'color:#dc2626;font-weight:bold;', msg));
            }

            function render(d) {
                out.textContent = '';

                var bad = !!d.is_vpn;
                var badge = el('div',
                    'display:inline-block;padding:8px 14px;border-radius:999px;font-weight:bold;color:#fff;margin-bottom:12px;background:' + (bad ? '#dc2626' : '#16a34a') + ';',
                    bad ? '🛡️ VPN / Proxy Detected' : '✅ No VPN / Proxy Detected');
                out.appendChild(badge);

                var rows = [
                    ['IP Address', d.ip + (d.is_own ? '  (your IP)' : '')],
                    ['Country', d.country],
                    ['Region', d.region],
                    ['City', d.city],
                    ['ISP', d.isp],
                    ['Server / ASN', d.server],
                    ['Timezone', d.timezone],
                    ['Local Time', d.local_time]
                ];
                if (bad && d.reasons && d.reasons.length) {
                    rows.push(['Why flagged', d.reasons.join(', ')]);
                }

                var box = el('div', 'border:1px solid rgba(128,128,128,.35);border-radius:8px;padding:10px 14px;word-break:break-word;');
                rows.forEach(function (r) {
                    if (!r[1]) { return; }
                    var line = el('div', '');
                    line.appendChild(el('strong', '', r[0] + ': '));
                    line.appendChild(document.createTextNode(r[1]));
                    box.appendChild(line);
                });
                out.appendChild(box);
            }

            function run(ip) {
                if (busy) { return; }
                busy = true;
                btn.disabled = true;
                out.textContent = 'Checking...';

                fetch(AJAX, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({ action: 'bd_news_ip_check', ip: ip || '' }).toString()
                })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        if (j && j.success && j.data) {
                            if (!ip) { input.value = j.data.ip; }
                            render(j.data);
                        } else {
                            showError((j && j.data && j.data.message) || 'Something went wrong.');
                        }
                    })
                    .catch(function () { showError('Network error. Please try again.'); })
                    .then(function () { busy = false; btn.disabled = false; });
            }

            btn.addEventListener('click', function () { run(input.value.trim()); });
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); run(input.value.trim()); }
            });

            run(''); // পেজ খুললেই নিজের IP চেক
        })();
        </script>
        <?php
        return ob_get_clean();
    }
}
add_shortcode( 'bd_ip_checker', 'bd_news_ip_checker_shortcode' );