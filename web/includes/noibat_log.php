<?php

declare(strict_types=1);

/**
 * 쇼핑몰 앱 로그: JSON 한 줄에 사건 하나. 공통 칸은 메신저 socket.log와 같다.
 * 로그인과 로그아웃은 회원과 관리자 모두 남긴다. 그 밖에는 Apache 로그로 구분하기 어려운 사건만 남긴다.
 * 사건 이름과 칸은 탐지 룰이 읽는 약속이므로, 바꿀 때는 룰도 함께 본다.
 * 비밀번호, 세션 ID, 토큰, SQL 원문은 넘기지 않는다.
 *
 * 쓰기에 실패해도 예외를 올려 보내지 않는다. 로그 때문에 쇼핑몰 요청이 실패하면 안 되기 때문이다.
 * 웹에서 직접 열리지 않도록 public 폴더 밖에 둔다.
 */
const NOIBAT_LOG_FILE = '/var/log/noibat-shop/app.log';
const NOIBAT_LOG_MAX_CHARS = 200;

/**
 * @param string|null $user 로그인한 계정의 아이디. 로그인 전이거나 알 수 없으면 null
 * @param array<string, mixed> $fields 사건별 칸
 */
function noibat_log(string $event, ?string $user, array $fields = []): void
{
    try {
        $record = [
            // 시간대 오프셋을 붙인 현지 시각
            'ts' => (new DateTimeImmutable())->format('Y-m-d\TH:i:s.vP'),
            'event' => $event,
            'src_ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            'src_port' => isset($_SERVER['REMOTE_PORT']) ? (int) $_SERVER['REMOTE_PORT'] : null,
            'user' => $user === null ? null : noibat_log_cut($user),
        ];
        foreach ($fields as $name => $value) {
            $record[$name] = is_string($value) ? noibat_log_cut($value) : $value;
        }
        // 줄바꿈과 따옴표는 JSON이 이스케이프하므로 입력값으로 가짜 줄을 만들 수 없다.
        $line = json_encode(
            $record,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
        $written = @file_put_contents(NOIBAT_LOG_FILE, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
    } catch (Throwable $error) {
        $written = false;
    }

    if (!$written) {
        // 칸의 값은 적지 않는다.
        error_log('noibat_log: app log write failed (event ' . $event . ')');
    }
}

function noibat_log_cut(string $value): string
{
    // u 플래그는 깨진 UTF-8에서 실패하므로 그때는 바이트로 자른다.
    if (preg_match('/^.{0,' . NOIBAT_LOG_MAX_CHARS . '}/us', $value, $match) === 1) {
        return $match[0];
    }
    return substr($value, 0, NOIBAT_LOG_MAX_CHARS);
}
