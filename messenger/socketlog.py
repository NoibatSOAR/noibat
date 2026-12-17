"""소켓 로그: JSON 한 줄에 사건 하나. 탐지 룰과 사고 분석이 이 파일을 읽는다.

사건 이름과 칸은 탐지 룰이 읽는 약속이므로, 바꿀 때는 룰도 함께 본다.
비밀번호, 세션 토큰, 메시지 원문은 적지 않는다(원문은 DB messages 표에 남음).

쓰기에 실패해도 예외를 올려 보내지 않는다. 이미 저장한 메시지나 이미 정지한 계정이 로그 때문에
실패로 바뀌면 안 되기 때문이다. 실패는 서비스 로그(journal)에 남기고, 그 줄만 빠진다.
"""

import json
import logging
import threading
from datetime import datetime
from pathlib import Path

log = logging.getLogger("messenger.socketlog")

# 쓰기 실패가 이어질 때 서비스 로그에 다시 알리는 간격(줄). 첫 실패는 바로 알린다.
REPORT_EVERY = 100


class SocketLog:
    def __init__(self, path: str | Path):
        self.path = Path(path)
        self.path.parent.mkdir(parents=True, exist_ok=True)
        self._lock = threading.Lock()
        self._failed = 0  # 연달아 쓰지 못한 줄 수

    def write(self, event: str, conn=None, **fields) -> None:
        try:
            record = {
                # 시간대 오프셋을 붙인 현지 시각
                "ts": datetime.now().astimezone().isoformat(timespec="milliseconds"),
                "event": event,
            }
            if conn is not None:
                record.update(conn=conn.cid, src_ip=conn.ip, src_port=conn.port, user=conn.username)
            record.update(fields)
            line = json.dumps(record, ensure_ascii=False, separators=(",", ":"))
            with self._lock, self.path.open("a", encoding="utf-8") as f:
                f.write(line + "\n")
        except Exception as exc:  # 디스크가 참, 권한 없음, 적을 수 없는 값 등
            self._report_failure(event, exc)
            return
        if self._failed:
            with self._lock:
                missed, self._failed = self._failed, 0
            if missed:
                log.warning("소켓 로그 쓰기 재개. 그동안 %d줄을 쓰지 못함", missed)

    def _report_failure(self, event: str, exc: Exception) -> None:
        """서비스 로그에 실패를 알린다. 사건의 필드 값은 적지 않는다(토큰·원문이 새지 않게)."""
        with self._lock:
            self._failed += 1
            count = self._failed
        if count == 1 or count % REPORT_EVERY == 0:
            reason = exc.strerror if isinstance(exc, OSError) and exc.strerror else ""
            log.error("소켓 로그 쓰기 실패 (연속 %d줄째, 사건 %s): %s %s. 요청 처리는 계속함",
                      count, event, type(exc).__name__, reason)
