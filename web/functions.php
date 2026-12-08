<?php declare(strict_types=1);

/**
 * ganglia-lite/web/functions.php
 *
 * Utility functions for the ganglia-lite web frontend.
 * Used by: index.php, graph.php, views/*.php
 *
 * All functions are standalone (no classes, no global variable dependencies).
 * Pass $conf or sub-arrays explicitly as parameters where needed.
 */

// ---------------------------------------------------------------------------
// Input sanitization
// ---------------------------------------------------------------------------

/**
 * Filter an identifier (hostname, cluster, metric, report name, etc.)
 * to only safe alphanumeric characters plus dot, underscore, and hyphen.
 * This allows IP addresses (e.g., "192.168.1.10") to pass through.
 *
 * Returns null if the value is null, empty, or exceeds max length.
 * Colons are stripped to prevent protocol injection.
 * Consecutive dots ("..") are collapsed to a single dot to prevent
 * path traversal.
 */
function filter_identifier(?string $value, int $maxLength = 128): ?string
{
    if ($value === null) {
        return null;
    }

    $filtered = preg_replace('/[^A-Za-z0-9._-]/', '', $value);
    if (!is_string($filtered) || $filtered === '') {
        return null;
    }

    // Collapse consecutive dots to prevent path traversal ("..").
    $filtered = (string) preg_replace('/\.{2,}/', '.', $filtered);

    if (strlen($filtered) > $maxLength) {
        return null;
    }

    return $filtered;
}

/**
 * Sanitize a string for safe display: strip tags, trim whitespace,
 * convert special chars to HTML entities.
 */
function sanitize(string $input): string
{
    $stripped = strip_tags($input);
    $trimmed  = trim($stripped);
    return htmlspecialchars($trimmed, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Return the value as a float if it is numeric, or null otherwise.
 */
function clean_number(mixed $value): ?float
{
    if (is_numeric($value)) {
        return (float) $value;
    }
    return null;
}

// ---------------------------------------------------------------------------
// Display helpers
// ---------------------------------------------------------------------------

/**
 * Convert a duration in seconds to a human-readable string.
 * Format: "Xd Xh Xm Xs" — zero-value components are omitted.
 * At minimum "0s" is returned when all components are zero.
 *
 * Examples:
 *   uptime(0)       => "0s"
 *   uptime(90061)   => "1d 1h 1m 1s"
 *   uptime(3600)    => "1h"
 */
function uptime(int $seconds): string
{
    if ($seconds < 0) {
        $seconds = 0;
    }

    $days    = intdiv($seconds, 86400);
    $seconds -= $days * 86400;
    $hours   = intdiv($seconds, 3600);
    $seconds -= $hours * 3600;
    $minutes = intdiv($seconds, 60);
    $seconds -= $minutes * 60;

    $parts = [];
    if ($days > 0) {
        $parts[] = "{$days}d";
    }
    if ($hours > 0) {
        $parts[] = "{$hours}h";
    }
    if ($minutes > 0) {
        $parts[] = "{$minutes}m";
    }
    if ($seconds > 0) {
        $parts[] = "{$seconds}s";
    }

    return $parts !== [] ? implode(' ', $parts) : '0s';
}

/**
 * Format a metric value for display, auto-scaling where appropriate.
 *
 * Scaling rules (matched against $units, case-insensitive):
 *   - Bytes / bytes/sec (units: "B", "bytes", "B/s", "bytes/sec", etc.)
 *     => 1024-based scaling to KB / MB / GB / TB
 *   - Percentage (units: "%")
 *     => "X.X%"
 *   - Integer / count (units: "", "count", "int", …, or value has no fractional part)
 *     => number_format with 0 decimals
 *   - Float fallback
 *     => number_format with 2 decimals, units appended
 */
function metric_format(mixed $value, string $units = ''): string
{
    $float = clean_number($value);
    if ($float === null) {
        return sanitize((string) $value);
    }

    $u = strtolower(trim($units));

    // Bytes / bytes-per-second: 1024-based scaling
    $byteUnits = ['b', 'bytes', 'byte', 'b/s', 'bytes/s', 'bytes/sec', 'b/sec'];
    if (in_array($u, $byteUnits, true)) {
        $thresholds = [
            [1024 ** 4, 'TB'],
            [1024 ** 3, 'GB'],
            [1024 ** 2, 'MB'],
            [1024,      'KB'],
            [1,         'B'],
        ];
        foreach ($thresholds as [$divisor, $suffix]) {
            if (abs($float) >= $divisor) {
                $scaled = $float / $divisor;
                return number_format($scaled, 2) . ' ' . $suffix;
            }
        }
        return number_format($float, 0) . ' B';
    }

    // Percentage
    if ($u === '%') {
        return number_format($float, 1) . '%';
    }

    // Integer / count (value has no fractional part, or units suggest integer)
    $intUnits = ['', 'count', 'int', 'integer', 'packets', 'errors', 'processes', 'jobs'];
    if (in_array($u, $intUnits, true) || (fmod(abs($float), 1.0) === 0.0)) {
        $formatted = number_format((int) round($float), 0);
        return $units !== '' ? $formatted . ' ' . $units : $formatted;
    }

    // Float fallback: 2 decimal places
    $formatted = number_format($float, 2);
    return $units !== '' ? $formatted . ' ' . $units : $formatted;
}

/**
 * Strip the domain portion from a fully-qualified domain name.
 * If $hostname is purely numeric (an IP address) or has no dot, return as-is.
 *
 * Examples:
 *   strip_domainname('web01.example.com')  => 'web01'
 *   strip_domainname('192.168.1.1')        => '192.168.1.1'
 *   strip_domainname('localhost')          => 'localhost'
 */
function strip_domainname(string $hostname): string
{
    $pos  = strpos($hostname, '.');
    if ($pos === false) {
        return $hostname;
    }
    $name = substr($hostname, 0, $pos);
    if (is_numeric($name)) {
        return $hostname;
    }
    return $name;
}

/**
 * Alternate between 'even' and 'odd' CSS row classes on each call.
 * Uses a static variable so state persists across calls within a request.
 */
function rowstyle(): string
{
    static $style = 'even';

    $style = ($style === 'even') ? 'odd' : 'even';
    return $style;
}

// ---------------------------------------------------------------------------
// Load color helpers
// ---------------------------------------------------------------------------

/**
 * Return a hex color string for the given load percentage, chosen from
 * $load_colors (typically $conf['load_colors']).
 *
 * Expected keys in $load_colors: '0-25', '25-50', '50-75', '75-100', '100+', 'down'
 *
 * @param float  $load        Load as a percentage 0–100+ (e.g., output of host_load_percent())
 * @param array<string,string> $load_colors  Map of range key => hex color
 */
function load_color(float $load, array $load_colors): string
{
    if ($load < 0.0) {
        return (string) ($load_colors['down'] ?? 'ffffff');
    }
    if ($load < 25.0) {
        return (string) ($load_colors['0-25'] ?? '00ff00');
    }
    if ($load < 50.0) {
        return (string) ($load_colors['25-50'] ?? 'ffff00');
    }
    if ($load < 75.0) {
        return (string) ($load_colors['50-75'] ?? 'ff8000');
    }
    if ($load < 100.0) {
        return (string) ($load_colors['75-100'] ?? 'ff0000');
    }
    return (string) ($load_colors['100+'] ?? '990000');
}

/**
 * 5-stop linear interpolation color for heatmap (Ganglia Protovis style).
 * Input: normalized load 0.0–1.0+  Output: hex color string (no #)
 * Stops: 0→#e2ecff  0.25→#caff98  0.5→#ffde5e  0.75→#ffa15e  1.0→#ff634f
 */
function heatmap_color(float $normalized_load): string
{
    $stops = [
        [0.00, 0xe2, 0xec, 0xff],
        [0.25, 0xca, 0xff, 0x98],
        [0.50, 0xff, 0xde, 0x5e],
        [0.75, 0xff, 0xa1, 0x5e],
        [1.00, 0xff, 0x63, 0x4f],
    ];

    $v = max(0.0, min(1.0, $normalized_load));

    for ($i = 1; $i < count($stops); $i++) {
        if ($v <= $stops[$i][0]) {
            $t = ($v - $stops[$i - 1][0]) / ($stops[$i][0] - $stops[$i - 1][0]);
            $r = (int) round($stops[$i - 1][1] + $t * ($stops[$i][1] - $stops[$i - 1][1]));
            $g = (int) round($stops[$i - 1][2] + $t * ($stops[$i][2] - $stops[$i - 1][2]));
            $b = (int) round($stops[$i - 1][3] + $t * ($stops[$i][3] - $stops[$i - 1][3]));
            return sprintf('%02x%02x%02x', $r, $g, $b);
        }
    }

    return 'ff634f';
}

/**
 * Calculate load as a percentage of available CPUs.
 *
 * @param float $load     1-minute load average
 * @param int   $cpu_num  Number of CPUs (0 treated as 1 to avoid division by zero)
 */
function host_load_percent(float $load, int $cpu_num): float
{
    return ($load / max($cpu_num, 1)) * 100.0;
}

// ---------------------------------------------------------------------------
// Graph URL helpers
// ---------------------------------------------------------------------------

/**
 * Build a graph.php URL from an array of query parameters.
 *
 * Common parameter keys:
 *   m  - metric name
 *   c  - cluster name
 *   h  - hostname
 *   r  - time range (e.g., 'hour', 'day')
 *   z  - graph size (e.g., 'default', 'small', 'large')
 *   g  - composite report name
 *
 * @param array<string,string|int|float> $params
 */
function get_graph_url(array $params): string
{
    return 'graph.php?' . http_build_query($params);
}

/**
 * Return the parameter array for a single-metric graph URL.
 *
 * @return array<string,string>
 */
function get_metric_graph_args(
    string $cluster,
    string $hostname,
    string $metric,
    string $range = 'hour',
    string $size  = 'default'
): array {
    return [
        'c' => $cluster,
        'h' => $hostname,
        'm' => $metric,
        'r' => $range,
        'z' => $size,
    ];
}

/**
 * Return the parameter array for a composite report graph URL
 * (e.g., cpu_report, mem_report, network_report).
 *
 * @return array<string,string>
 */
function get_report_graph_args(
    string $cluster,
    string $hostname,
    string $report,
    string $range = 'hour',
    string $size  = 'default'
): array {
    return [
        'c' => $cluster,
        'h' => $hostname,
        'g' => $report,
        'r' => $range,
        'z' => $size,
    ];
}

// ---------------------------------------------------------------------------
// HTML helpers
// ---------------------------------------------------------------------------

/**
 * Shorthand for htmlspecialchars with ENT_QUOTES|ENT_HTML5 and UTF-8.
 * Safe to use in HTML attribute values and element content.
 */
function h(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

// ---------------------------------------------------------------------------
// rrdtool execution helpers  (used by graph.php and stacked.php)
// ---------------------------------------------------------------------------

/**
 * Execute a shell command and stream its output directly to the client.
 * Equivalent to the my_passthru() found in the original ganglia-web.
 */
function my_passthru(string $cmd): void
{
    ob_start();
    passthru($cmd);
    $output = ob_get_contents();
    ob_end_clean();
    if (is_string($output)) {
        echo $output;
    }
}

/**
 * Convert HSV colour values to an RGB array.
 * Ported from the original ganglia-web stacked.php.
 *
 * @return array{0:float,1:float,2:float}
 */
function HSV_TO_RGB(float $H, float $S, float $V): array
{
    if ($S == 0) {
        $R = $G = $B = $V * 255;
    } else {
        $var_H = $H * 6;
        $var_i = floor($var_H);
        $var_1 = $V * (1 - $S);
        $var_2 = $V * (1 - $S * ($var_H - $var_i));
        $var_3 = $V * (1 - $S * (1 - ($var_H - $var_i)));

        if ($var_i == 0)      { $var_R = $V;     $var_G = $var_3; $var_B = $var_1; }
        elseif ($var_i == 1)  { $var_R = $var_2; $var_G = $V;     $var_B = $var_1; }
        elseif ($var_i == 2)  { $var_R = $var_1; $var_G = $V;     $var_B = $var_3; }
        elseif ($var_i == 3)  { $var_R = $var_1; $var_G = $var_2; $var_B = $V;     }
        elseif ($var_i == 4)  { $var_R = $var_3; $var_G = $var_1; $var_B = $V;     }
        elseif ($var_i == 5)  { $var_R = $V;     $var_G = $var_1; $var_B = $var_2; }
        else                  { return [255.0, 255.0, 255.0]; }

        $R = $var_R * 255;
        $G = $var_G * 255;
        $B = $var_B * 255;
    }
    return [$R, $G, $B];
}

/**
 * Return a hex colour string for a given 0–1 position in HSV colour wheel.
 * Used by stacked.php to assign a distinct colour per host stack.
 */
function get_col(float $value): string
{
    [$r, $g, $b] = HSV_TO_RGB($value, 1, 0.9);
    return sprintf('%02X%02X%02X', (int) round($r), (int) round($g), (int) round($b));
}
