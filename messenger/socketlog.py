"""소켓 로그: JSON 한 줄에 사건 하나. 탐지 룰과 사고 분석이 이 파일을 읽는다.

사건 이름과 칸은 탐지 룰이 읽는 약속이므로, 바꿀 때는 룰도 함께 본다.
비밀번호, 세션 토큰, 메시지 원문은 적지 않는다(원문은 DB messages 표에 남음).
"""

import json
import threading
from datetime import datetime
from pathlib import Path


class SocketLog:
    def __init__(self, path: str | Path):
        self.path = Path(path)
        self.path.parent.mkdir(parents=True, exist_ok=True)
        self._lock = threading.Lock()

    def write(self, event: str, conn=None, **fields) -> None:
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
