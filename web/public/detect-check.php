<?php

declare(strict_types=1);

/**
 * Noibat SOAR 탐지 벤치마크 하니스 (Apache/PHP 버전).
 *
 * 쓰임: 실제 공격 없이 "정상 / SQL 삽입 / 로그인 실패 반복 / 인증 결과" 같은
 * 합성 이벤트를 만들어 로그 파일에 적는다. SOAR 엔진이 그 이벤트를 제대로
 * 탐지·집계하는지 시험하는 용도. 로그 쓰기는 POST 요청으로 호출한다.
 *
 * 사용법 (curl 등):
 *   GET  /detect-check.php                 → 사용 가능한 케이스 목록(JSON). 로그는 쓰지 않는다.
 *   POST /detect-check.php  (case=...)     → 그 케이스 실행 후 요약(JSON). 로그를 쓴다.
 *   쓰기는 POST만 받는다. GET으로 case를 주면 405를 돌려준다.
 *
 * 켜는 법: 환경변수 TA_ENABLE_BENCHMARK=1 일 때만 로그를 쓴다. 아니면 403.
 * 로그 위치: 환경변수 TA_BENCHMARK_LOG 필수(탐지 엔진이 읽는 공유 경로). 없으면 500.
 *   Apache(systemd)는 PrivateTmp 때문에 /tmp를 프로세스별로 따로 쓸 수 있어 기본 경로를 두지 않는다.
 *   Apache 실행 계정(www-data)이 그 경로에 쓸 수 있어야 한다.
 *
 * 로그 모양: rules/wazuh/local_rules.xml의 룰이 읽는 줄에 맞춘다.
 *   normal   → Apache access.log 줄(응답 200). 경보가 나지 않아야 한다.
 *   sqli-*   → Apache error.log의 ModSecurity 949110 줄(탐지 전용 모드). 룰 100001.
 *              같은 요청은 unique_id가 같다. 횟수는 대응 엔진이 unique_id로 센다.
 *   login-*  → Apache access.log의 /admin/login.php 401 줄. 룰 100101, 120초 안에 5번이면 100150.
 *              주소가 같아 이어서 실행하면 횟수가 합쳐진다. 다음 실행까지 120초 넘게 기다린다.
 *   auth-*   → 맞는 룰이 아직 없어 JSON 줄로 둔다.
 * 가짜 로그 표시: noibat-detect-check 글자와 run_id가 줄마다 들어 있다.
 */

const BENCHMARK_IP = '192.0.2.10';
const BENCHMARK_MARK = 'noibat-detect-check';

const BENCHMARK_CASES = [
    'normal'          => ['kind' => 'normal',         'requests' => 1],
    'sqli-duplicate'  => ['kind' => 'sqli',           'requests' => 1, 'copies' => 3],
    'sqli-threshold'  => ['kind' => 'sqli',           'requests' => 3],
    'login-below'     => ['kind' => 'login_failure',  'requests' => 4],
    'login-threshold' => ['kind' => 'login_failure',  'requests' => 5],
    'auth-missing'    => ['kind' => 'authentication', 'requests' => 1, 'authOutcome' => 'missing'],
    'auth-invalid'    => ['kind' => 'authentication', 'requests' => 1, 'authOutcome' => 'invalid'],
    'auth-expired'    => ['kind' => 'authentication', 'requests' => 1, 'authOutcome' => 'expired'],
    'auth-valid'      => ['kind' => 'authentication', 'requests' => 1, 'authOutcome' => 'valid'],
];

function benchmarkLogPath(): string
{
    $fromEnv = getenv('TA_BENCHMARK_LOG');
    return is_string($fromEnv) ? $fromEnv : '';
}

function benchmarkUuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/** Apache access.log(combined) 모양의 한 줄. */
function accessLogLine(string $runId, string $request, int $status): string
{
    return sprintf(
        '%s - - [%s] "%s HTTP/1.1" %d 1024 "-" "%s/%s"',
        BENCHMARK_IP,
        date('d/M/Y:H:i:s O'),
        $request,
        $status,
        BENCHMARK_MARK,
        $runId
    );
}

/** Apache error.log에 ModSecurity(CRS)가 남기는 최종 판단 949110 모양의 한 줄. */
function wafLogLine(string $runId, string $uniqueId): string
{
    return sprintf(
        '[%s] [security2:error] [pid 1000] [client %s:50000] [client %s] ModSecurity: Warning. '
        . 'Operator GE matched 5 at TX:anomaly_score. '
        . '[file "/usr/share/modsecurity-crs/rules/REQUEST-949-BLOCKING-EVALUATION.conf"] [line "94"] '
        . '[id "949110"] [msg "Inbound Anomaly Score Exceeded (Total Score: 5)"] [severity "CRITICAL"] '
        . '[ver "OWASP_CRS/3.3.5"] [tag "%s"] [tag "%s"] [hostname "www.example.com"] [uri "/"] [unique_id "%s"]',
        (new DateTimeImmutable())->format('D M d H:i:s.u Y'),
        BENCHMARK_IP,
        BENCHMARK_IP,
        BENCHMARK_MARK,
        $runId,
        $uniqueId
    );
}

function authJsonLine(string $runId, int $request, int $copy, string $kind, string $outcome): string
{
    return json_encode([
        'benchmark_source' => 'noibat-local',
        'benchmark_case'   => $kind,
        'benchmark_ip'     => BENCHMARK_IP,
        'run_id'           => $runId,
        'request_id'       => $runId . '-' . $request,
        'event_id'         => $runId . '-' . $request . '-' . $copy,
        'crs_rule_id'      => null,
        'auth_outcome'     => $outcome,
        'auth_decision'    => $outcome === 'valid' ? 'allow' : 'deny',
        'timestamp'        => gmdate('Y-m-d\TH:i:s\Z'),
        'benchmark_mark'   => BENCHMARK_MARK,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function buildBenchmarkEvents(array $testCase, string $runId): array
{
    $copies = $testCase['copies'] ?? 1;
    $events = [];

    for ($request = 1; $request <= $testCase['requests']; $request++) {
        // 실제 unique_id처럼 27글자로 만든다. 같은 요청의 복사본은 같은 값을 쓴다.
        $uniqueId = rtrim(strtr(base64_encode(random_bytes(20)), '+/', '-_'), '=');
        for ($copy = 1; $copy <= $copies; $copy++) {
            $events[] = [
                'request_id' => $runId . '-' . $request,
                'line'       => match ($testCase['kind']) {
                    'normal'         => accessLogLine($runId, 'GET /', 200),
                    'sqli'           => wafLogLine($runId, $uniqueId),
                    'login_failure'  => accessLogLine($runId, 'POST /admin/login.php', 401),
                    'authentication' => authJsonLine($runId, $request, $copy, $testCase['kind'], $testCase['authOutcome']),
                },
            ];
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

$caseName = $_POST['case'] ?? $_GET['case'] ?? '';
$caseName = is_string($caseName) ? trim($caseName) : '';

if ($caseName === '') {
    respondJson(200, [
        'usage'  => 'POST detect-check.php with case=<name>',
        'cases'  => array_keys(BENCHMARK_CASES),
    ]);
}

if (!isset(BENCHMARK_CASES[$caseName])) {
    respondJson(404, ['error' => 'Unknown benchmark case', 'cases' => array_keys(BENCHMARK_CASES)]);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    respondJson(405, ['error' => 'Use POST to write benchmark events']);
}

if (getenv('TA_ENABLE_BENCHMARK') !== '1') {
    respondJson(403, ['error' => 'Benchmark is disabled. Set TA_ENABLE_BENCHMARK=1 to enable it.']);
}

$logPath = benchmarkLogPath();
if ($logPath === '') {
    respondJson(500, ['error' => 'Set TA_BENCHMARK_LOG to a log path shared with the detection engine']);
}

$runId = benchmarkUuid();
$events = buildBenchmarkEvents(BENCHMARK_CASES[$caseName], $runId);

$lines = '';
foreach ($events as $event) {
    $lines .= $event['line'] . "\n";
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
    'run_id'            => $runId,
    'events'            => count($events),
    'distinct_requests' => count($requestIds),
    'log'               => $logPath,
]);
