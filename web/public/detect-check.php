<?php

declare(strict_types=1);

/**
 * Noibat SOAR 탐지 벤치마크 하니스 (Apache/PHP 버전).
 *
 * 쓰임: 실제 공격 없이 "정상 / SQL 삽입 / 로그인 실패 반복 / 인증 결과" 같은
 * 합성 이벤트를 만들어 로그 파일에 적는다. SOAR 엔진이 그 이벤트를 제대로
 * 탐지·집계하는지 시험하는 용도. 브라우저에서 도메인 주소로 바로 호출한다.
 *
 * 사용법 (브라우저 또는 curl):
 *   GET  /detect-check.php                 → 사용 가능한 케이스 목록(JSON)
 *   GET  /detect-check.php?case=sqli-threshold   → 그 케이스 실행 후 요약(JSON)
 *   POST /detect-check.php  (case=...)     → 동일
 *
 * 로그 위치: 환경변수 TA_BENCHMARK_LOG, 없으면 시스템 임시폴더의 noibat-benchmark.jsonl.
 * Apache 실행 계정(www-data)이 그 경로에 쓸 수 있어야 한다.
 */

const BENCHMARK_CASES = [
    'normal'          => ['kind' => 'normal',         'requests' => 1],
    'sqli-duplicate'  => ['kind' => 'sqli',           'requests' => 1, 'copies' => 3],
    'sqli-threshold'  => ['kind' => 'sqli',           'requests' => 3],
    'login-below'     => ['kind' => 'login_failure',  'requests' => 7],
    'login-threshold' => ['kind' => 'login_failure',  'requests' => 8],
    'auth-missing'    => ['kind' => 'authentication', 'requests' => 1, 'authOutcome' => 'missing'],
    'auth-invalid'    => ['kind' => 'authentication', 'requests' => 1, 'authOutcome' => 'invalid'],
    'auth-expired'    => ['kind' => 'authentication', 'requests' => 1, 'authOutcome' => 'expired'],
    'auth-valid'      => ['kind' => 'authentication', 'requests' => 1, 'authOutcome' => 'valid'],
];

function benchmarkLogPath(): string
{
    $fromEnv = getenv('TA_BENCHMARK_LOG');
    if (is_string($fromEnv) && $fromEnv !== '') {
        return $fromEnv;
    }
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'noibat-benchmark.jsonl';
}

function benchmarkUuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

function buildBenchmarkEvents(array $testCase): array
{
    $runId = benchmarkUuid();
    $timestamp = gmdate('Y-m-d\TH:i:s\Z');
    $copies = $testCase['copies'] ?? 1;
    $events = [];

    for ($request = 1; $request <= $testCase['requests']; $request++) {
        for ($copy = 1; $copy <= $copies; $copy++) {
            $event = [
                'benchmark_source' => 'noibat-local',
                'benchmark_case'   => $testCase['kind'],
                'benchmark_ip'     => '192.0.2.10',
                'run_id'           => $runId,
                'request_id'       => $runId . '-' . $request,
                'event_id'         => $runId . '-' . $request . '-' . $copy,
                'crs_rule_id'      => $testCase['kind'] === 'sqli' ? 942100 : null,
            ];
            if (isset($testCase['authOutcome'])) {
                $event['auth_outcome'] = $testCase['authOutcome'];
                $event['auth_decision'] = $testCase['authOutcome'] === 'valid' ? 'allow' : 'deny';
            }
            $event['timestamp'] = $timestamp;
            $events[] = $event;
        }
    }
    return $events;
}

function respondJson(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit;
}

$caseName = $_GET['case'] ?? $_POST['case'] ?? '';
$caseName = is_string($caseName) ? trim($caseName) : '';

if ($caseName === '') {
    respondJson(200, [
        'usage'  => 'detect-check.php?case=<name>',
        'cases'  => array_keys(BENCHMARK_CASES),
        'log'    => benchmarkLogPath(),
    ]);
}

if (!isset(BENCHMARK_CASES[$caseName])) {
    respondJson(404, ['error' => 'Unknown benchmark case', 'cases' => array_keys(BENCHMARK_CASES)]);
}

$events = buildBenchmarkEvents(BENCHMARK_CASES[$caseName]);

$logPath = benchmarkLogPath();
$lines = '';
foreach ($events as $event) {
    $lines .= json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}
if (@file_put_contents($logPath, $lines, FILE_APPEND | LOCK_EX) === false) {
    respondJson(500, ['error' => 'Unable to write benchmark log', 'log' => $logPath]);
}

$requestIds = [];
foreach ($events as $event) {
    $requestIds[$event['request_id']] = true;
}

respondJson(202, [
    'case'              => $caseName,
    'run_id'            => $events[0]['run_id'],
    'events'            => count($events),
    'distinct_requests' => count($requestIds),
    'log'               => $logPath,
]);
