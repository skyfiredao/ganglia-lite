<?php declare(strict_types=1);

final class GangliaData
{
    private \PDO $pdo;

    public function __construct(string $db_path)
    {
        $this->pdo = new \PDO('sqlite:' . $db_path, null, null, [
            \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY,
        ]);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function get_clusters(): array
    {
        $sql = <<<'SQL'
            SELECT
                c.name AS cluster_name,
                SUM(CASE WHEN h.status = 'up' AND h.enabled = 1 THEN 1 ELSE 0 END) AS hosts_up,
                SUM(CASE WHEN h.status != 'up' AND h.enabled = 1 THEN 1 ELSE 0 END) AS hosts_down
            FROM clusters c
            LEFT JOIN hosts h ON h.cluster = c.name
            GROUP BY c.name
            ORDER BY c.name
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();

        $result = [];
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $name = (string) $row['cluster_name'];
            $result[$name] = [
                'name' => $name,
                'hosts_up' => (int) ($row['hosts_up'] ?? 0),
                'hosts_down' => (int) ($row['hosts_down'] ?? 0),
            ];
        }

        return $result;
    }

    public function get_cluster_info(string $cluster): array
    {
        $sql = <<<'SQL'
            SELECT
                c.name AS cluster_name,
                SUM(CASE WHEN h.status = 'up' AND h.enabled = 1 THEN 1 ELSE 0 END) AS hosts_up,
                SUM(CASE WHEN h.status != 'up' AND h.enabled = 1 THEN 1 ELSE 0 END) AS hosts_down
            FROM clusters c
            LEFT JOIN hosts h ON h.cluster = c.name
            WHERE c.name = :cluster
            GROUP BY c.name
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':cluster', $cluster, \PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return [
                'NAME' => $cluster,
                'LOCALTIME' => time(),
                'HOSTS_UP' => 0,
                'HOSTS_DOWN' => 0,
            ];
        }

        return [
            'NAME' => (string) $row['cluster_name'],
            'LOCALTIME' => time(),
            'HOSTS_UP' => (int) ($row['hosts_up'] ?? 0),
            'HOSTS_DOWN' => (int) ($row['hosts_down'] ?? 0),
        ];
    }

    public function get_hosts(string $cluster): array
    {
        $sql = <<<'SQL'
            SELECT
                hostname,
                ip,
                display_name,
                os_name,
                os_release,
                machine_type,
                cpu_num,
                boot_time,
                last_seen,
                status,
                enabled
            FROM hosts
            WHERE cluster = :cluster AND enabled = 1
            ORDER BY hostname
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':cluster', $cluster, \PDO::PARAM_STR);
        $stmt->execute();

        $result = ['up' => [], 'down' => []];

        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $hostname = (string) $row['hostname'];
            $display = (string) ($row['display_name'] ?? '');
            $entry = [
                'NAME' => $hostname,
                'DISPLAY_NAME' => $display !== '' ? $display : $hostname,
                'IP' => (string) ($row['ip'] ?? ''),
                'REPORTED' => (int) ($row['last_seen'] ?? 0),
                'OS_NAME' => (string) ($row['os_name'] ?? ''),
                'OS_RELEASE' => (string) ($row['os_release'] ?? ''),
                'MACHINE_TYPE' => (string) ($row['machine_type'] ?? ''),
                'CPU_NUM' => (int) ($row['cpu_num'] ?? 0),
                'BOOT_TIME' => (int) ($row['boot_time'] ?? 0),
                'STATUS' => (string) ($row['status'] ?? 'unknown'),
                'LOCATION' => '',
            ];

            $bucket = ((string) ($row['status'] ?? '') === 'up') ? 'up' : 'down';
            $result[$bucket][$hostname] = $entry;
        }

        return $result;
    }

    public function get_host_info(string $cluster, string $hostname): ?array
    {
        $sql = <<<'SQL'
            SELECT
                hostname,
                ip,
                display_name,
                os_name,
                os_release,
                machine_type,
                cpu_num,
                boot_time,
                last_seen,
                status
            FROM hosts
            WHERE cluster = :cluster AND hostname = :hostname
            LIMIT 1
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':cluster', $cluster, \PDO::PARAM_STR);
        $stmt->bindValue(':hostname', $hostname, \PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $display = (string) ($row['display_name'] ?? '');
        return [
            'NAME' => (string) $row['hostname'],
            'DISPLAY_NAME' => $display !== '' ? $display : (string) $row['hostname'],
            'IP' => (string) ($row['ip'] ?? ''),
            'REPORTED' => (int) ($row['last_seen'] ?? 0),
            'OS_NAME' => (string) ($row['os_name'] ?? ''),
            'OS_RELEASE' => (string) ($row['os_release'] ?? ''),
            'MACHINE_TYPE' => (string) ($row['machine_type'] ?? ''),
            'CPU_NUM' => (int) ($row['cpu_num'] ?? 0),
            'BOOT_TIME' => (int) ($row['boot_time'] ?? 0),
            'STATUS' => (string) ($row['status'] ?? 'unknown'),
            'LOCATION' => '',
        ];
    }

    public function get_metrics(string $cluster): array
    {
        $sql = <<<'SQL'
            SELECT
                h.hostname,
                h.ip,
                h.display_name,
                h.os_name,
                h.os_release,
                h.machine_type,
                h.cpu_num,
                h.boot_time,
                h.last_seen,
                mv.metric,
                mv.value,
                COALESCE(md.type, 'gauge') AS metric_type,
                COALESCE(md.units, '') AS metric_units,
                COALESCE(md.slope, 'both') AS metric_slope,
                COALESCE(md.title, mv.metric) AS metric_title,
                COALESCE(md.group_name, '') AS metric_group
            FROM hosts h
            LEFT JOIN metric_values mv ON mv.host = h.hostname
            LEFT JOIN metric_defs md ON md.name = mv.metric
            WHERE h.cluster = :cluster AND h.enabled = 1
            ORDER BY h.hostname, mv.metric
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':cluster', $cluster, \PDO::PARAM_STR);
        $stmt->execute();

        $result = [];
        $hostMeta = [];

        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $hostname = (string) $row['hostname'];

            if (!isset($result[$hostname])) {
                $result[$hostname] = [];
            }

            $hostMeta[$hostname] = [
                'ip' => (string) ($row['ip'] ?? ''),
                'os_name' => (string) ($row['os_name'] ?? ''),
                'os_release' => (string) ($row['os_release'] ?? ''),
                'machine_type' => (string) ($row['machine_type'] ?? ''),
                'cpu_num' => (int) ($row['cpu_num'] ?? 0),
                'boot_time' => (int) ($row['boot_time'] ?? 0),
                'last_seen' => (int) ($row['last_seen'] ?? 0),
            ];

            if (!isset($row['metric']) || $row['metric'] === null || $row['metric'] === '') {
                continue;
            }

            $metricName = (string) $row['metric'];
            $result[$hostname][$metricName] = [
                'NAME' => $metricName,
                'VAL' => (string) ($row['value'] ?? ''),
                'TYPE' => (string) ($row['metric_type'] ?? 'gauge'),
                'UNITS' => (string) ($row['metric_units'] ?? ''),
                'SLOPE' => (string) ($row['metric_slope'] ?? 'both'),
                'TITLE' => (string) ($row['metric_title'] ?? $metricName),
                'GROUP' => (string) ($row['metric_group'] ?? ''),
            ];
        }

        foreach ($hostMeta as $hostname => $meta) {
            $this->injectSyntheticMetrics($result[$hostname], $meta);
        }

        return $result;
    }

    public function get_host_metrics(string $cluster, string $hostname): array
    {
        $sql = <<<'SQL'
            SELECT
                h.hostname,
                h.ip,
                h.os_name,
                h.os_release,
                h.machine_type,
                h.cpu_num,
                h.boot_time,
                h.last_seen,
                mv.metric,
                mv.value,
                COALESCE(md.type, 'gauge') AS metric_type,
                COALESCE(md.units, '') AS metric_units,
                COALESCE(md.slope, 'both') AS metric_slope,
                COALESCE(md.title, mv.metric) AS metric_title,
                COALESCE(md.group_name, '') AS metric_group
            FROM hosts h
            LEFT JOIN metric_values mv ON mv.host = h.hostname
            LEFT JOIN metric_defs md ON md.name = mv.metric
            WHERE h.cluster = :cluster
              AND h.hostname = :hostname
            ORDER BY mv.metric
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':cluster', $cluster, \PDO::PARAM_STR);
        $stmt->bindValue(':hostname', $hostname, \PDO::PARAM_STR);
        $stmt->execute();

        $result = [];
        $hostMeta = null;

        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $hostMeta = [
                'ip' => (string) ($row['ip'] ?? ''),
                'os_name' => (string) ($row['os_name'] ?? ''),
                'os_release' => (string) ($row['os_release'] ?? ''),
                'machine_type' => (string) ($row['machine_type'] ?? ''),
                'cpu_num' => (int) ($row['cpu_num'] ?? 0),
                'boot_time' => (int) ($row['boot_time'] ?? 0),
                'last_seen' => (int) ($row['last_seen'] ?? 0),
            ];

            if (!isset($row['metric']) || $row['metric'] === null || $row['metric'] === '') {
                continue;
            }

            $metricName = (string) $row['metric'];
            $result[$metricName] = [
                'NAME' => $metricName,
                'VAL' => (string) ($row['value'] ?? ''),
                'TYPE' => (string) ($row['metric_type'] ?? 'gauge'),
                'UNITS' => (string) ($row['metric_units'] ?? ''),
                'SLOPE' => (string) ($row['metric_slope'] ?? 'both'),
                'TITLE' => (string) ($row['metric_title'] ?? $metricName),
                'GROUP' => (string) ($row['metric_group'] ?? ''),
            ];
        }

        if ($hostMeta === null) {
            $hostInfo = $this->get_host_info($cluster, $hostname);
            if ($hostInfo === null) {
                return [];
            }

            $hostMeta = [
                'ip' => (string) ($hostInfo['IP'] ?? ''),
                'os_name' => (string) ($hostInfo['OS_NAME'] ?? ''),
                'os_release' => (string) ($hostInfo['OS_RELEASE'] ?? ''),
                'machine_type' => (string) ($hostInfo['MACHINE_TYPE'] ?? ''),
                'cpu_num' => (int) ($hostInfo['CPU_NUM'] ?? 0),
                'boot_time' => (int) ($hostInfo['BOOT_TIME'] ?? 0),
                'last_seen' => (int) ($hostInfo['REPORTED'] ?? 0),
            ];
        }

        $this->injectSyntheticMetrics($result, $hostMeta);

        return $result;
    }

    public function get_cluster_summary(string $cluster): array
    {
        $sql = <<<'SQL'
            SELECT metric, sum_value, num_hosts, avg_value
            FROM cluster_summary
            WHERE cluster = :cluster
            ORDER BY metric
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':cluster', $cluster, \PDO::PARAM_STR);
        $stmt->execute();

        $result = [];
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $metricName = (string) $row['metric'];
            $result[$metricName] = [
                'SUM' => (float) ($row['sum_value'] ?? 0),
                'NUM' => (int) ($row['num_hosts'] ?? 0),
                'AVG' => (float) ($row['avg_value'] ?? 0),
            ];
        }

        return $result;
    }

    public function get_metric_groups(string $cluster, string $hostname): array
    {
        $metrics = $this->get_host_metrics($cluster, $hostname);
        $result = [];

        foreach ($metrics as $metricName => $metric) {
            $group = (string) ($metric['GROUP'] ?? '');
            if ($group === '') {
                $group = 'misc';
            }

            if (!isset($result[$group])) {
                $result[$group] = [];
            }

            $result[$group][$metricName] = $metric;
        }

        ksort($result);
        return $result;
    }

    /**
     * Inject synthetic metrics derived from host metadata (boot_time, IP, OS, etc.)
     * into a metric result array. These pseudo-metrics maintain compatibility with
     * Ganglia's classic view templates which expect them as regular metric entries.
     */
    private function injectSyntheticMetrics(array &$result, array $meta): void
    {
        $result['gmond_started'] = [
            'NAME' => 'gmond_started',
            'VAL' => (string) $meta['boot_time'],
            'TYPE' => 'uint32',
            'UNITS' => 's',
            'SLOPE' => 'zero',
            'TITLE' => 'gmond started',
            'GROUP' => 'core',
        ];
        $result['last_reported'] = [
            'NAME' => 'last_reported',
            'VAL' => $this->uptime_string(max(0, time() - (int) $meta['last_seen'])),
            'TYPE' => 'string',
            'UNITS' => '',
            'SLOPE' => 'zero',
            'TITLE' => 'last reported',
            'GROUP' => 'core',
        ];
        $result['ip_address'] = [
            'NAME' => 'ip_address',
            'VAL' => (string) $meta['ip'],
            'TYPE' => 'string',
            'UNITS' => '',
            'SLOPE' => 'zero',
            'TITLE' => 'ip address',
            'GROUP' => 'core',
        ];
        $result['os_name'] = [
            'NAME' => 'os_name',
            'VAL' => (string) $meta['os_name'],
            'TYPE' => 'string',
            'UNITS' => '',
            'SLOPE' => 'zero',
            'TITLE' => 'os name',
            'GROUP' => 'core',
        ];
        $result['os_release'] = [
            'NAME' => 'os_release',
            'VAL' => (string) $meta['os_release'],
            'TYPE' => 'string',
            'UNITS' => '',
            'SLOPE' => 'zero',
            'TITLE' => 'os release',
            'GROUP' => 'core',
        ];
        $result['machine_type'] = [
            'NAME' => 'machine_type',
            'VAL' => (string) $meta['machine_type'],
            'TYPE' => 'string',
            'UNITS' => '',
            'SLOPE' => 'zero',
            'TITLE' => 'machine type',
            'GROUP' => 'core',
        ];
        $result['cpu_num'] = [
            'NAME' => 'cpu_num',
            'VAL' => (string) $meta['cpu_num'],
            'TYPE' => 'uint16',
            'UNITS' => 'CPUs',
            'SLOPE' => 'zero',
            'TITLE' => 'cpu count',
            'GROUP' => 'core',
        ];
    }

    public function uptime_string(int $seconds): string
    {
        $seconds = max(0, $seconds);

        $days = intdiv($seconds, 86400);
        $seconds -= $days * 86400;

        $hours = intdiv($seconds, 3600);
        $seconds -= $hours * 3600;

        $minutes = intdiv($seconds, 60);
        $seconds -= $minutes * 60;

        return sprintf('%dd %dh %dm %ds', $days, $hours, $minutes, $seconds);
    }
}

function ganglia_data(?string $db_path = null): GangliaData {
    static $instance = null;
    if ($instance === null) {
        $path = $db_path ?? ($GLOBALS['conf']['sqlite_db'] ?? '/var/lib/ganglia-lite/state.db');
        $instance = new GangliaData($path);
    }
    return $instance;
}
