<?php
/**
 * Build client-side VLESS-over-WS/TLS chains from a Marzban subscription.
 * The Iran URI is read only from the process environment and is never logged.
 */
function zz_tunnel_parse_vless_uri($uri)
{
    $parts = parse_url(trim($uri));
    if (!$parts || empty($parts['scheme']) || strtolower($parts['scheme']) !== 'vless'
        || empty($parts['host']) || empty($parts['user'])) {
        throw new RuntimeException('IRAN_VLESS_URI معتبر نیست.');
    }
    parse_str(isset($parts['query']) ? $parts['query'] : '', $q);
    $network = strtolower(isset($q['type']) ? $q['type'] : 'tcp');
    $security = strtolower(isset($q['security']) ? $q['security'] : 'none');
    if ($network !== 'ws' || $security !== 'tls') {
        throw new RuntimeException('لینک ایران باید VLESS + WS + TLS باشد.');
    }
    $host = isset($q['host']) ? $q['host'] : (isset($q['sni']) ? $q['sni'] : $parts['host']);
    $sni = isset($q['sni']) ? $q['sni'] : $host;
    return array(
        'address' => $parts['host'],
        'port' => isset($parts['port']) ? (int)$parts['port'] : 443,
        'id' => rawurldecode($parts['user']),
        'encryption' => isset($q['encryption']) ? $q['encryption'] : 'none',
        'network' => 'ws',
        'security' => 'tls',
        'serverName' => $sni,
        'host' => $host,
        'path' => isset($q['path']) ? $q['path'] : '/',
        'fingerprint' => isset($q['fp']) ? $q['fp'] : 'chrome',
        'allowInsecure' => isset($q['allowInsecure']) && $q['allowInsecure'] === '1',
    );
}

function zz_tunnel_fetch_subscription($url)
{
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($url, PHP_URL_SCHEME)), array('http','https'), true)) {
        throw new RuntimeException('آدرس Subscription معتبر نیست.');
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 35,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'v2rayNG/1.8.5',
        CURLOPT_HTTPHEADER => array('Accept: */*'),
    ));
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($body === false || $status < 200 || $status >= 300) {
        throw new RuntimeException('دریافت Subscription ناموفق بود. HTTP ' . $status . ($error ? ' - ' . $error : ''));
    }
    $decoded = base64_decode(preg_replace('/\s+/', '', trim($body)), true);
    if ($decoded !== false && strpos($decoded, '://') !== false) $body = $decoded;
    return preg_split('/\r\n|\r|\n/', trim($body));
}

function zz_tunnel_parse_vless_node($uri)
{
    $p = parse_url(trim($uri));
    if (!$p || strtolower(isset($p['scheme']) ? $p['scheme'] : '') !== 'vless'
        || empty($p['host']) || empty($p['user'])) return null;
    parse_str(isset($p['query']) ? $p['query'] : '', $q);
    if (strtolower(isset($q['type']) ? $q['type'] : 'tcp') !== 'ws'
        || strtolower(isset($q['security']) ? $q['security'] : 'none') !== 'tls') return null;
    $host = isset($q['host']) ? $q['host'] : (isset($q['sni']) ? $q['sni'] : $p['host']);
    $sni = isset($q['sni']) ? $q['sni'] : $host;
    return array(
        'address' => $p['host'], 'port' => isset($p['port']) ? (int)$p['port'] : 443,
        'id' => rawurldecode($p['user']), 'encryption' => isset($q['encryption']) ? $q['encryption'] : 'none',
        'network' => 'ws', 'security' => 'tls', 'serverName' => $sni, 'host' => $host,
        'path' => isset($q['path']) ? $q['path'] : '/',
        'fingerprint' => isset($q['fp']) ? $q['fp'] : 'chrome',
        'allowInsecure' => isset($q['allowInsecure']) && $q['allowInsecure'] === '1',
        'remark' => isset($p['fragment']) ? rawurldecode($p['fragment']) : 'VLESS WS TLS'
    );
}

function zz_tunnel_build_config($node, $iran, $index)
{
    return array(
        'log' => array('loglevel' => 'warning'),
        'inbounds' => array(array(
            'tag' => 'socks-in', 'listen' => '127.0.0.1', 'port' => 10808, 'protocol' => 'socks',
            'settings' => array('auth' => 'noauth', 'udp' => true, 'userLevel' => 8),
            'sniffing' => array('enabled' => true, 'destOverride' => array('http','tls','quic'))
        )),
        'outbounds' => array(
            array(
                'tag' => 'proxy', 'protocol' => 'vless',
                'settings' => array('vnext' => array(array(
                    'address' => $node['address'], 'port' => $node['port'],
                    'users' => array(array('id' => $node['id'], 'encryption' => $node['encryption'], 'level' => 8))
                ))),
                'streamSettings' => array(
                    'network' => 'ws', 'security' => 'tls',
                    'sockopt' => array('dialerProxy' => 'iran'),
                    'tlsSettings' => array('serverName' => $node['serverName'], 'allowInsecure' => $node['allowInsecure'], 'fingerprint' => $node['fingerprint']),
                    'wsSettings' => array('path' => $node['path'], 'headers' => array('Host' => $node['host']))
                ),
                'mux' => array('enabled' => false)
            ),
            array(
                'tag' => 'iran', 'protocol' => 'vless',
                'settings' => array('vnext' => array(array(
                    'address' => $iran['address'], 'port' => $iran['port'],
                    'users' => array(array('id' => $iran['id'], 'encryption' => $iran['encryption'], 'level' => 8))
                ))),
                'streamSettings' => array(
                    'network' => 'ws', 'security' => 'tls',
                    'tlsSettings' => array('serverName' => $iran['serverName'], 'allowInsecure' => $iran['allowInsecure'], 'fingerprint' => $iran['fingerprint']),
                    'wsSettings' => array('path' => $iran['path'], 'headers' => array('Host' => $iran['host']))
                )
            ),
            array('tag' => 'direct', 'protocol' => 'freedom'),
            array('tag' => 'block', 'protocol' => 'blackhole')
        ),
        'routing' => array(
            'domainStrategy' => 'AsIs',
            'rules' => array(
                array('type' => 'field', 'outboundTag' => 'block', 'network' => 'udp', 'port' => '443'),
                array('type' => 'field', 'outboundTag' => 'proxy', 'network' => 'tcp,udp')
            )
        ),
        'remarks' => $node['remark'] !== '' ? $node['remark'] : 'Tunnel ' . $index
    );
}

function zz_tunnel_generate($subscription_url)
{
    $enabled = strtolower((string)getenv('TUNNEL_ENABLED')) === 'true';
    if (!$enabled) throw new RuntimeException('قابلیت دریافت تونل غیرفعال است.');
    $iranUri = getenv('IRAN_VLESS_URI');
    if (!$iranUri) throw new RuntimeException('IRAN_VLESS_URI در تنظیمات سرور تعریف نشده است.');
    $iran = zz_tunnel_parse_vless_uri($iranUri);
    $lines = zz_tunnel_fetch_subscription($subscription_url);
    $maxNodes = getenv('TUNNEL_MAX_NODES');
    $maxNodes = ($maxNodes === false || $maxNodes === '') ? 0 : max(0, (int)$maxNodes);
    $configs = array();
    foreach ($lines as $line) {
        $node = zz_tunnel_parse_vless_node($line);
        if ($node === null) continue;
        $configs[] = zz_tunnel_build_config($node, $iran, count($configs) + 1);
        if ($maxNodes > 0 && count($configs) >= $maxNodes) break;
    }
    if (!$configs) throw new RuntimeException('هیچ کانفیگ VLESS + WS + TLS در Subscription پیدا نشد.');
    return $configs;
}
