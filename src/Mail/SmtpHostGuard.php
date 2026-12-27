<?php

namespace GP247\Core\Mail;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Tells whether a mail server address points inside the server's own network.
 *
 * The mail server of a store is chosen by whoever manages that store; without this check the
 * site could be made to open connections to its database, cache or cloud metadata service. The
 * root store is not checked: only an administrator sets it, and a local relay is common there.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-store-smtp-public-host
 * @aidlc-adr compat-foundation_mail-delivery-hardening
 */
final class SmtpHostGuard
{
    /**
     * @param string $host    Host name or IP address as typed.
     * @param bool   $resolve Also look the name up; without it only the spelling is judged.
     * @return bool
     */
    public static function internal(string $host, bool $resolve = false): bool
    {
        $host = strtolower(trim($host, " \t\r\n[]."));
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::internalIp($host);
        }
        // "redis", "localhost" and names of the local network; 127.1, 0x7f.1 and 2130706433 are
        // other spellings of an IPv4 address the system resolver accepts.
        if (!str_contains($host, '.') || preg_match('/\.(localhost|local|internal|lan|intranet|home\.arpa)$/', $host) || preg_match('/(^|\.)(0x[0-9a-f]*|[0-9]+)$/', $host)) {
            return true;
        }
        if (!$resolve) {
            return false;
        }
        $ips = @gethostbynamel($host) ?: [];
        foreach ((function_exists('dns_get_record') ? @dns_get_record($host, DNS_AAAA) : false) ?: [] as $record) {
            $ips[] = (string) ($record['ipv6'] ?? '');
        }
        foreach (array_filter($ips) as $ip) {
            if (self::internalIp($ip)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $ip
     * @return bool Private, loopback, link-local, reserved or carrier-internal address.
     */
    private static function internalIp(string $ip): bool
    {
        return IpUtils::isPrivateIp($ip)
            || IpUtils::checkIp($ip, ['100.64.0.0/10', '64:ff9b::/96'])
            || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
