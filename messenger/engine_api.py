"""엔진 전용 통로: 대응 엔진만 부르는 HTTPS 주소. 채팅(8080)과 같은 프로세스, 다른 포트(8443).

범용 HTTP 서버가 아니다. 엔진 한 곳이 보내는 짧은 요청만 받도록 좁혔다.
HTTP/1.1, 연결 하나에 요청 하나, GET은 본문 없음, POST는 Content-Length가 하나 있는 본문.
Transfer-Encoding(chunked), Expect, Upgrade, 압축 본문, 헤더 줄 접기는 받지 않는다.

요청이 지나는 순서. 앞에서 막히면 뒤로 가지 않는다.
  1. TLS 연결(3초 안에). 실패하면 여기까지 오지 않고 기록도 없다
  2. 상대 주소 확인. 허용 주소가 아니면 응답 없이 끊는다          ip_denied
  3. 동시 처리 2건. 넘으면 기다리게 하지 않고 거절                  503 busy
  4. 요청줄과 헤더(8KiB, 32줄, 본문까지 5초 안에)                   431, 408, 400, 413
  5. 토큰(Authorization: Bearer)                                    401 unauthorized
  6. 메서드, 본문 형식, 본문 읽기(16KiB), 경로                      405, 415, 408, 404
  7. 기능별 형식 검사(계정 이름, JSON의 칸과 값)                    404, 400
  8. 횟수 한도. 알림, 조회, 정지, 복구를 따로 센다                  429 rate_limited + Retry-After
  9. 기능(여기서부터 DB를 쓴다)
크기와 시간 제한이 토큰 확인보다 앞에 있다. 허용 주소의 다른 프로그램도 토큰 없이 4번까지는 온다.

횟수 한도는 "이동하는 최근 N초 동안 M건"이다. 토큰과 형식 검사를 통과한 요청만 세고, DB 일을 하기 전에
센다. 그래서 결과가 거절(403, 409, 없는 계정 404)이거나 이미 그 상태(changed:false)여도 한 건이다.
넘친 요청은 세지 않고 429로 돌려보내며, Retry-After에 다시 보낼 수 있을 때까지 남은 초를 올림해 넣는다.

모든 요청은 소켓 로그에 engine_api 한 줄로 남는다(거절 포함). 토큰, Authorization 헤더, 요청 본문은
적지 않는다. 요청이 TLS 연결을 마치지 못하면(평문 HTTP, 3초 초과) 줄이 남지 않는다.

기능
  POST /engine/alert  {"alert_id","body"} → {"message_id","duplicate"}
      관제 방에 알림 한 줄. 방(soc), 종류(alert), 보낸 사람 표시는 서버가 정한다.
      같은 alert_id로 같은 글이 다시 오면 저장하지 않고 앞의 번호와 duplicate:true를 준다.
  GET /engine/users/<계정> → {"status","role","session_count"}
      계정 하나의 상태(pending, active, disabled), 역할, 유효한 로그인 수. 읽기만 한다.
  POST /engine/users/<계정>/status  {"status":"disabled"|"active"} → {"status","changed"}
      정지와 복구. 이미 그 상태면 changed:false. 정지하면 그 계정의 로그인이 그 자리에서 무효가 되고,
      열려 있던 연결을 닫는 일은 답한 뒤에 한다(연결이 닫히기를 기다리느라 답이 늦지 않게).
      바꾸지 않는 계정: owner(역할), 예외 계정 목록(MSG_ENGINE_EXEMPT_USERS)에 있는 계정 → 403,
      승인 전 계정 → 409. 예외 계정 목록이 없거나 형식이 틀리면 정지·복구만 503으로 거절한다.
"""

import asyncio
import hashlib
import ipaddress
import json
import logging
import math
import os
import re
import secrets
import ssl
import time
from collections import OrderedDict, deque
from dataclasses import dataclass, field

from store import StoreError

log = logging.getLogger("messenger.engine")

HEADER_MAX = 8 * 1024      # 요청줄과 헤더를 합친 바이트
HEADER_LINES_MAX = 32      # 헤더 줄 수
BODY_MAX = 16 * 1024       # 본문 바이트. 알림 글 1,000자가 넉넉히 들어간다
TLS_TIMEOUT = 3.0          # TLS 연결
REQUEST_TIMEOUT = 5.0      # TLS 연결 뒤 요청을 다 받을 때까지
MAX_ACTIVE = 2             # 동시에 처리하는 요청 수
ALERT_BODY_MAX = 1000      # 알림 글의 글자 수
ALERT_REMEMBER = 1000      # 중복을 가려내려고 기억하는 최근 알림 수(메모리. 재시작하면 비워진다)

# 횟수 한도의 기본값. 종류: (건수, 초) = 이동하는 최근 N초 동안 받는 요청 수. 값은 예시이고 실제 요청 양을
# 본 뒤 다시 정한다. 정지만 창이 긴 것은 잘못된 자동 정지가 이어질 때 사람이 끼어들 시간을 두려는 것이다.
# 복구는 정지 한도에 막히지 않게 따로 센다.
LIMITS = {
    "alert": (20, 10),      # 알림
    "lookup": (20, 10),     # 계정 조회
    "suspend": (3, 60),     # 정지(disabled)
    "recover": (6, 10),     # 복구(active)
}
LIMIT_ENV = {"alert": "MSG_ENGINE_LIMIT_ALERT", "lookup": "MSG_ENGINE_LIMIT_LOOKUP",
             "suspend": "MSG_ENGINE_LIMIT_SUSPEND", "recover": "MSG_ENGINE_LIMIT_RECOVER"}
LIMIT_NAMES = {"alert": "알림", "lookup": "조회", "suspend": "정지", "recover": "복구"}

_NAME = re.compile(r"[!#$%&'*+.^_`|~0-9A-Za-z-]+")
_METHOD = re.compile(r"[A-Z]{1,16}")
_TARGET = re.compile(r"/[!-~]*")
_LENGTH = re.compile(r"[0-9]{1,9}")
_TOKEN_CHARS = r"[A-Za-z0-9._~+/=-]"
_ALERT_ID = re.compile(r"[a-z0-9-]{1,64}")
_USER_PATH = re.compile(r"/engine/users/([^/?#]*)")
_STATUS_PATH = re.compile(r"/engine/users/([^/?#]*)/status")
_PROTECTED_ROLES = ("owner",)  # admin도 정지 대상. owner는 잘못된 정지를 되돌릴 복구용 계정이라 남긴다
_USERNAME = re.compile(r"[a-z0-9_]{3,32}")          # server.py의 USERNAME_RE와 같다
_BEARER = re.compile(rf"[Bb][Ee][Aa][Rr][Ee][Rr] ({_TOKEN_CHARS}{{1,512}})")
_ONCE = {"host", "authorization", "content-length", "content-type"}                 # 두 번 오면 거절
_REFUSED = {"transfer-encoding", "expect", "upgrade", "content-encoding"}           # 오면 거절
_REASON = {200: "OK", 400: "Bad Request", 401: "Unauthorized", 403: "Forbidden", 404: "Not Found",
           405: "Method Not Allowed", 408: "Request Timeout", 409: "Conflict", 413: "Content Too Large",
           415: "Unsupported Media Type", 429: "Too Many Requests", 431: "Request Header Fields Too Large",
           500: "Internal Server Error", 503: "Service Unavailable"}


class Reject(Exception):
    """요청을 거절한다. code는 응답 본문 {"error": code}와 호출 기록의 result에 그대로 들어간다."""

    def __init__(self, status: int, code: str, headers: dict | None = None):
        super().__init__(code)
        self.status, self.code, self.headers = status, code, headers or {}


@dataclass(frozen=True)
class Request:
    method: str
    target: str
    headers: dict          # 이름은 소문자
    content_length: int


def parse_head(head: bytes, *, header_max: int = HEADER_MAX, lines_max: int = HEADER_LINES_MAX,
               body_max: int = BODY_MAX) -> Request:
    """요청줄과 헤더(빈 줄까지)를 해석한다. I/O가 없는 순수 함수이고, 받지 않는 것은 Reject로 올린다."""
    bad = Reject(400, "bad_request")
    if len(head) > header_max:
        raise Reject(431, "headers_too_large")
    if not head.endswith(b"\r\n\r\n"):
        raise bad
    try:
        lines = head[:-4].decode("ascii").split("\r\n")
    except UnicodeDecodeError:
        raise bad from None
    if len(lines) - 1 > lines_max:
        raise Reject(431, "headers_too_large")
    if any(c != "\t" and (c < " " or c == "\x7f") for line in lines for c in line):
        raise bad  # 줄 안에 남은 CR·LF와 제어 문자
    parts = lines[0].split(" ")
    if len(parts) != 3:
        raise bad
    method, target, version = parts
    if not _METHOD.fullmatch(method) or not _TARGET.fullmatch(target) or version != "HTTP/1.1":
        raise bad
    headers: dict[str, str] = {}
    for line in lines[1:]:
        name, colon, value = line.partition(":")
        if not colon or not _NAME.fullmatch(name):
            raise bad  # 이름 없는 줄, 콜론 앞 공백, 공백으로 시작하는 줄(줄 접기)
        name, value = name.lower(), value.strip(" \t")
        if name in _REFUSED:
            raise bad
        if name in headers:
            if name in _ONCE:
                raise bad
            headers[name] += ", " + value
        else:
            headers[name] = value
    if not headers.get("host"):
        raise bad
    length = 0
    if "content-length" in headers:
        if not _LENGTH.fullmatch(headers["content-length"]):
            raise bad
        length = int(headers["content-length"])
    elif method == "POST":
        raise bad  # 본문이 어디서 끝나는지 알 수 없다
    if method == "GET" and length:
        raise bad
    if length > body_max:
        raise Reject(413, "body_too_large")
    return Request(method, target, headers, length)


def parse_json_object(body: bytes, allowed: set) -> dict:
    """본문을 JSON 객체로 읽는다. 객체가 아니거나, 같은 이름이 두 번 나오거나, 정해진 이름이
    빠지거나 더 있으면 거절한다(엔진이 방이나 보낸 사람을 정하려는 칸을 조용히 무시하지 않는다)."""
    bad = Reject(400, "bad_request")

    def pairs(items):
        if len({k for k, _ in items}) != len(items):
            raise ValueError("duplicate key")
        return dict(items)

    try:
        data = json.loads(body.decode("utf-8"), object_pairs_hook=pairs)
    except (ValueError, RecursionError):               # UTF-8이 아님, JSON이 아님, 같은 이름이 두 번
        raise bad from None
    if not isinstance(data, dict) or set(data) != allowed:
        raise bad
    return data


def parse_alert(body: bytes) -> tuple[str, str, bytes]:
    """알림 요청 본문 → (alert_id, 글, 글의 SHA-256). 형식이 맞지 않으면 400."""
    data = parse_json_object(body, {"alert_id", "body"})
    alert_id, text = data["alert_id"], data["body"]
    if not isinstance(alert_id, str) or not _ALERT_ID.fullmatch(alert_id):
        raise Reject(400, "bad_request")
    if not isinstance(text, str) or not text.strip() or len(text) > ALERT_BODY_MAX:
        raise Reject(400, "bad_request")
    try:
        digest = hashlib.sha256(text.encode("utf-8")).digest()
    except UnicodeEncodeError:                         # 짝이 맞지 않는 대리 문자. DB에 저장할 수 없다
        raise Reject(400, "bad_request") from None
    return alert_id, text, digest


@dataclass
class _Reply:
    status: int
    payload: dict
    headers: dict = field(default_factory=dict)
    linger: bool = False   # 상대가 보내던 것을 잠깐 읽어 버린 뒤 닫는다


@dataclass
class _Call:
    """호출 기록 한 줄에 들어갈 것. 기능을 처리하는 쪽이 채운다."""
    peer: tuple = ("?", 0)                          # 보낸 쪽 주소와 포트
    actor: str | None = None                        # 토큰이 맞으면 "engine"
    op: str | None = None                           # alert, get_user, set_status
    target: str | None = None                       # 대상 계정
    requested_status: str | None = None             # set_status일 때만 줄에 들어간다
    outcome: dict = field(default_factory=dict)     # changed, alert_id, message_id, duplicate


class Window:
    """이동하는 최근 seconds초 동안 limit건. 받은 요청의 시각만 메모리에 둔다(재시작하면 비워진다)."""

    def __init__(self, limit: int, seconds: float, clock=time.monotonic):
        self.limit, self.seconds, self._clock = limit, seconds, clock
        self._times: deque[float] = deque()

    def take(self) -> int:
        """한 건을 센다. 받았으면 0. 한도가 찼으면 세지 않고, 다시 보낼 수 있을 때까지 남은 초(올림)를 준다.
        확인과 등록 사이에 기다리는 곳이 없어서 동시에 온 요청도 한도를 넘기지 못한다."""
        now = self._clock()
        while self._times and now - self._times[0] >= self.seconds:
            self._times.popleft()
        if len(self._times) < self.limit:
            self._times.append(now)
            return 0
        return max(1, math.ceil(self._times[0] + self.seconds - now))


async def _discard(reader: asyncio.StreamReader, seconds: float = 0.5, limit: int = 64 * 1024) -> None:
    """거절 응답을 보낸 뒤 상대가 아직 보내던 것을 잠깐 읽어 버린다.
    읽지 않은 것이 남은 채로 닫으면 연결이 강제로 끊겨 상대가 응답을 못 받을 수 있다."""
    try:
        async with asyncio.timeout(seconds):
            while limit > 0:
                chunk = await reader.read(min(4096, limit))
                if not chunk:
                    return
                limit -= len(chunk)
    except (TimeoutError, OSError):
        pass


class EngineApi:
    def __init__(self, app, slog, *, token: str, allowed_ip: str, header_max: int = HEADER_MAX,
                 lines_max: int = HEADER_LINES_MAX, body_max: int = BODY_MAX,
                 request_timeout: float = REQUEST_TIMEOUT, max_active: int = MAX_ACTIVE,
                 alert_remember: int = ALERT_REMEMBER, exempt_users=None, limits=None,
                 clock=time.monotonic):
        self.app = app      # Messenger. 기능을 얹을 때 쓴다
        self.slog = slog
        self._token = token.encode("ascii")
        self.allowed_ip = ipaddress.ip_address(allowed_ip)
        self.header_max, self.lines_max, self.body_max = header_max, lines_max, body_max
        self.request_timeout, self.max_active = request_timeout, max_active
        self._active = 0
        self.alert_remember = alert_remember
        self._alerts: OrderedDict[str, tuple[bytes, int]] = OrderedDict()   # alert_id → (글의 해시, 메시지 번호)
        self._alert_lock = asyncio.Lock()
        self._tasks: set[asyncio.Task] = set()         # 응답 뒤에 이어서 하는 일(실시간 전달, 연결 닫기)
        # 엔진이 정지·복구할 수 없는 계정 이름들. None이면 목록을 읽지 못한 것이고 정지·복구를 받지 않는다.
        self.exempt = None if exempt_users is None else frozenset(exempt_users)
        self._status_lock = asyncio.Lock()
        # 횟수 한도. 통로 하나에 종류마다 창 하나(부르는 쪽이 엔진 한 곳뿐이라 상대별로 나누지 않는다)
        self._limits = {kind: Window(n, sec, clock) for kind, (n, sec) in {**LIMITS, **(limits or {})}.items()}

    def _count(self, kind: str) -> None:
        """이 요청을 한 건으로 센다. 한도가 찼으면 429."""
        wait = self._limits[kind].take()
        if wait:
            raise Reject(429, "rate_limited", {"Retry-After": str(wait)})

    async def start(self, host: str, port: int, certfile: str, keyfile: str, *,
                    tls_timeout: float = TLS_TIMEOUT) -> asyncio.Server:
        ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        ctx.minimum_version = ssl.TLSVersion.TLSv1_2
        ctx.load_cert_chain(certfile, keyfile)
        return await asyncio.start_server(self._on_connect, host, port, ssl=ctx, limit=self.header_max,
                                          ssl_handshake_timeout=tls_timeout, ssl_shutdown_timeout=1.0)

    # ------------------------------------------------------------- 연결 하나
    async def _on_connect(self, reader: asyncio.StreamReader, writer: asyncio.StreamWriter) -> None:
        started = time.monotonic()
        peer = writer.get_extra_info("peername") or ("?", 0)
        call, reply, result = _Call(peer=peer), None, "internal_error"
        try:
            if not self._is_allowed(peer[0]):
                result = "ip_denied"                       # 응답 없이 끊는다
            elif self._active >= self.max_active:
                reply, result = _Reply(503, {"error": "busy"}, {"Retry-After": "1"}, linger=True), "busy"
            else:
                self._active += 1
                try:
                    reply, result = await self._handle(reader, call)
                except Exception:                          # 여기서 난 오류가 채팅 쪽으로 번지지 않게 한다
                    log.exception("엔진 통로 처리 중 오류")
                    reply, result = _Reply(500, {"error": "internal_error"}), "internal_error"
                finally:
                    self._active -= 1
            if reply is not None:
                try:
                    await self._send(writer, reply)
                except (OSError, TimeoutError):
                    pass                                   # 응답을 보내는 중에 상대가 끊음
        finally:
            record = {"src_ip": peer[0], "src_port": peer[1], "actor": call.actor, "op": call.op,
                      "target": call.target}
            if call.requested_status is not None:
                record["requested_status"] = call.requested_status
            record.update(result=result, http_status=reply.status if reply else None,
                          elapsed_ms=round((time.monotonic() - started) * 1000), **call.outcome)
            self.slog.write("engine_api", None, **record)
            if reply is not None and reply.linger:
                await _discard(reader)
            writer.close()
            try:
                await asyncio.wait_for(writer.wait_closed(), 2)
            except (OSError, TimeoutError):
                pass

    def _is_allowed(self, ip: str) -> bool:
        try:
            addr = ipaddress.ip_address(ip)
        except ValueError:
            return False
        if addr.version == 6 and addr.ipv4_mapped:
            addr = addr.ipv4_mapped
        return addr == self.allowed_ip

    async def _handle(self, reader: asyncio.StreamReader, call: _Call) -> tuple[_Reply | None, str]:
        try:
            async with asyncio.timeout(self.request_timeout):
                try:
                    head = await reader.readuntil(b"\r\n\r\n")
                except asyncio.LimitOverrunError:
                    raise Reject(431, "headers_too_large") from None
                req = parse_head(head, header_max=self.header_max, lines_max=self.lines_max,
                                 body_max=self.body_max)
                self._check_token(req)
                call.actor = "engine"
                if req.method not in ("GET", "POST"):
                    raise Reject(405, "method_not_allowed", {"Allow": "GET, POST"})
                if req.method == "POST":
                    kind = req.headers.get("content-type", "").partition(";")[0].strip().lower()
                    if kind != "application/json":
                        raise Reject(415, "unsupported_media_type")
                body = await reader.readexactly(req.content_length) if req.content_length else b""
        except Reject as r:                                # 본문을 읽기 전에 거절
            return _Reply(r.status, {"error": r.code}, r.headers, linger=True), r.code
        except TimeoutError:
            return _Reply(408, {"error": "request_timeout"}, linger=True), "request_timeout"
        except (asyncio.IncompleteReadError, OSError):
            return None, "client_closed"                   # 요청을 다 보내기 전에 상대가 끊음
        try:
            status, payload = await self._dispatch(req, body, call)
        except Reject as r:
            return _Reply(r.status, {"error": r.code}, r.headers), r.code
        return _Reply(status, payload), "ok"

    def _check_token(self, req: Request) -> None:
        m = _BEARER.fullmatch(req.headers.get("authorization", ""))
        if m is None or not secrets.compare_digest(m.group(1).encode("ascii"), self._token):
            raise Reject(401, "unauthorized", {"WWW-Authenticate": "Bearer"})

    async def _dispatch(self, req: Request, body: bytes, call: _Call) -> tuple[int, dict]:
        """경로에 맞는 기능을 부른다."""
        if req.target == "/engine/alert":
            call.op = "alert"
            if req.method != "POST":
                raise Reject(405, "method_not_allowed", {"Allow": "POST"})
            return await self._op_alert(body, call)
        m = _STATUS_PATH.fullmatch(req.target)
        if m is not None:
            call.op = "set_status"
            if req.method != "POST":
                raise Reject(405, "method_not_allowed", {"Allow": "POST"})
            return await self._op_set_status(m.group(1), body, call)
        m = _USER_PATH.fullmatch(req.target)
        if m is not None:
            call.op = "get_user"
            if req.method != "GET":
                raise Reject(405, "method_not_allowed", {"Allow": "GET"})
            return await self._op_get_user(m.group(1), call)
        raise Reject(404, "not_found")

    async def _store(self, awaitable):
        """메신저(저장소)를 부른다. DB에 닿지 않으면 503, 그 밖의 저장 오류는 500이 된다."""
        try:
            return await awaitable
        except StoreError as e:
            if e.code == "db_unavailable":
                raise Reject(503, "db_unavailable") from None
            raise

    # ------------------------------------------------------------- 계정 조회
    async def _op_get_user(self, name: str, call: _Call) -> tuple[int, dict]:
        if not _USERNAME.fullmatch(name):
            raise Reject(404, "user_not_found")        # 계정 이름이 될 수 없는 글자. 기록에도 적지 않는다
        call.target = name
        self._count("lookup")
        info = await self._store(self.app.user_summary(name))
        if info is None:
            raise Reject(404, "user_not_found")
        return 200, {"status": info["status"], "role": info["role"], "session_count": info["session_count"]}

    # ------------------------------------------------------------- 정지·복구
    async def _op_set_status(self, name: str, body: bytes, call: _Call) -> tuple[int, dict]:
        if not _USERNAME.fullmatch(name):
            raise Reject(404, "user_not_found")
        call.target = name
        status = parse_json_object(body, {"status"})["status"]
        if not isinstance(status, str) or status not in ("disabled", "active"):
            raise Reject(400, "bad_request")
        call.requested_status = status
        if self.exempt is None:
            raise Reject(503, "exempt_list_unavailable")
        self._count("suspend" if status == "disabled" else "recover")
        # 확인 → 변경을 한 묶음으로. 같은 요청이 동시에 둘 와도 한 번만 바뀐다.
        async with self._status_lock:
            info = await self._store(self.app.user_summary(name))
            if info is None:
                raise Reject(404, "user_not_found")
            if info["role"] in _PROTECTED_ROLES or name in self.exempt:
                raise Reject(403, "protected_account")     # 정지도 복구도 하지 않는다
            if info["status"] == "pending":
                raise Reject(409, "pending_account")
            if info["status"] == status:
                call.outcome["changed"] = False
                return 200, {"status": status, "changed": False}
            # DB 변경 → (정지면) 로그인 무효화 → set_status 줄. 여기까지 끝나야 답한다.
            closing = await self._store(self.app.engine_change_status(name, status, call.peer))
        call.outcome["changed"] = True
        # 열려 있던 연결을 닫고 관리자 화면을 갱신하는 일은 답한 뒤에 한다.
        self._later(self.app.after_status_change(closing), f"{name} 상태 변경 뒤 연결 닫기·목록 갱신")
        return 200, {"status": status, "changed": True}

    # ------------------------------------------------------------- 알림
    async def _op_alert(self, body: bytes, call: _Call) -> tuple[int, dict]:
        alert_id, text, digest = parse_alert(body)
        call.outcome["alert_id"] = alert_id
        self._count("alert")
        # 확인 → 저장 → 등록을 한 묶음으로. 같은 알림이 동시에 둘 와도 한 건만 저장된다.
        async with self._alert_lock:
            seen = self._alerts.get(alert_id)
            if seen is not None:
                if not secrets.compare_digest(seen[0], digest):
                    raise Reject(409, "alert_id_conflict")
                call.outcome.update(message_id=seen[1], duplicate=True)
                return 200, {"message_id": seen[1], "duplicate": True}
            m = await self._store(self.app.save_alert(text))
            self._alerts[alert_id] = (digest, m.message_id)
            while len(self._alerts) > self.alert_remember:
                self._alerts.popitem(last=False)
        call.outcome.update(message_id=m.message_id, duplicate=False)
        # 저장이 끝났으니 답한다. 화면으로 보내는 일은 뒤에서 한다(느린 접속자가 응답을 늦추지 않게).
        self._later(self.app.announce_alert(m), f"알림 {m.message_id}번 실시간 전달")
        return 200, {"message_id": m.message_id, "duplicate": False}

    def _later(self, coro, what: str) -> None:
        task = asyncio.get_running_loop().create_task(coro)
        self._tasks.add(task)                          # 끝날 때까지 참조를 잡아 둔다

        def done(t: asyncio.Task) -> None:
            self._tasks.discard(t)
            if not t.cancelled() and t.exception() is not None:
                log.error("%s 실패: %s. 저장된 것은 그대로임", what, type(t.exception()).__name__)
        task.add_done_callback(done)

    async def _send(self, writer: asyncio.StreamWriter, reply: _Reply) -> None:
        body = json.dumps(reply.payload, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
        head = [f"HTTP/1.1 {reply.status} {_REASON.get(reply.status, 'Error')}",
                "Content-Type: application/json; charset=utf-8", f"Content-Length: {len(body)}",
                "Cache-Control: no-store", "Connection: close",
                *(f"{k}: {v}" for k, v in reply.headers.items())]
        writer.write(("\r\n".join(head) + "\r\n\r\n").encode("ascii") + body)
        await asyncio.wait_for(writer.drain(), self.request_timeout)


# ------------------------------------------------------------- 설정과 시작
class ConfigError(Exception):
    pass


@dataclass(frozen=True)
class EngineConfig:
    token: str
    allowed_ip: str
    host: str
    port: int
    certfile: str
    keyfile: str
    exempt: frozenset | None = None     # None이면 목록을 읽지 못한 것
    exempt_state: str = "missing"       # missing, malformed, empty, ok
    limits: dict = field(default_factory=lambda: dict(LIMITS))   # 종류 → (건수, 초)


def parse_limit(value, default: tuple[int, int]) -> tuple[int, int]:
    """'건수/초'(예: 3/60)를 읽는다. 변수가 없거나 비어 있으면 기본값. 한도를 끄는 값은 없다
    (건수 1~10000, 초 1~3600). 모양이 다르면 ValueError."""
    if value is None or not value.strip():
        return default
    m = re.fullmatch(r"(\d{1,5})/(\d{1,4})", value.strip())
    if m is None or not 1 <= int(m.group(1)) <= 10000 or not 1 <= int(m.group(2)) <= 3600:
        raise ValueError(value)
    return int(m.group(1)), int(m.group(2))


def parse_exempt(value) -> tuple[frozenset | None, str]:
    """MSG_ENGINE_EXEMPT_USERS=a,b 를 읽는다. 변수가 없으면 (None, "missing"), 이름이 될 수 없는 것이
    하나라도 있으면 (None, "malformed"). 빈 값을 일부러 적은 것은 빈 목록으로 받는다("empty")."""
    if value is None:
        return None, "missing"
    if not value.strip():
        return frozenset(), "empty"
    names = [n.strip() for n in value.split(",")]
    if not all(_USERNAME.fullmatch(n) for n in names):
        return None, "malformed"
    return frozenset(names), "ok"


def load_config(env) -> EngineConfig | None:
    """환경 변수에서 통로 설정을 읽는다. 토큰이 비어 있으면 None(통로를 열지 않는다).
    오류 문장에 토큰 값은 넣지 않는다."""
    token = (env.get("MSG_ENGINE_TOKEN") or "").strip()
    if not token:
        return None
    if not re.fullmatch(rf"{_TOKEN_CHARS}{{1,512}}", token):
        raise ConfigError("MSG_ENGINE_TOKEN에 쓸 수 없는 글자가 있거나 너무 김")
    allowed = (env.get("MSG_ENGINE_ALLOWED_IP") or "").strip()
    try:
        ipaddress.ip_address(allowed)
    except ValueError:
        raise ConfigError("MSG_ENGINE_ALLOWED_IP는 엔진의 IP 주소 하나여야 함") from None
    try:
        port = int((env.get("MSG_ENGINE_PORT") or "8443").strip())
    except ValueError:
        port = 0
    if not 1 <= port <= 65535:
        raise ConfigError("MSG_ENGINE_PORT는 1~65535의 숫자여야 함")
    exempt, exempt_state = parse_exempt(env.get("MSG_ENGINE_EXEMPT_USERS"))
    limits = {}
    for kind, name in LIMIT_ENV.items():
        try:
            limits[kind] = parse_limit(env.get(name), LIMITS[kind])
        except ValueError:
            raise ConfigError(f"{name}는 '건수/초' 모양이어야 함(예: 3/60. 건수 1~10000, 초 1~3600)") from None
    return EngineConfig(
        token=token, allowed_ip=allowed, port=port, exempt=exempt, exempt_state=exempt_state, limits=limits,
        host=(env.get("MSG_ENGINE_HOST") or "127.0.0.1").strip(),
        certfile=(env.get("MSG_ENGINE_CERT") or "/etc/noibat-messenger/engine.crt").strip(),
        keyfile=(env.get("MSG_ENGINE_KEY") or "/etc/noibat-messenger/engine.key").strip())


async def start_from_env(app, slog, env=os.environ) -> asyncio.Server | None:
    """설정이 있으면 통로를 연다. 열지 못해도 예외를 올리지 않는다. 채팅(8080)은 계속 돌아야 한다."""
    try:
        cfg = load_config(env)
        if cfg is None:
            log.info("엔진 통로: 열지 않음 (MSG_ENGINE_TOKEN이 비어 있음)")
            return None
        if len(cfg.token) < 32:
            log.warning("엔진 통로: 토큰이 32자보다 짧음")
        api = EngineApi(app, slog, token=cfg.token, allowed_ip=cfg.allowed_ip, exempt_users=cfg.exempt,
                        limits=cfg.limits)
        server = await api.start(cfg.host, cfg.port, cfg.certfile, cfg.keyfile)
    except ConfigError as e:
        log.error("엔진 통로를 열지 못함: %s. 채팅은 계속 동작", e)
        return None
    except OSError as e:   # 인증서·개인키를 못 읽음, 포트를 못 엶 (ssl.SSLError도 OSError)
        log.error("엔진 통로를 열지 못함: %s %s. 채팅은 계속 동작", type(e).__name__, e.strerror or "")
        return None
    log.info("엔진 통로 시작: https://%s:%d/ (허용 주소 %s)", cfg.host, cfg.port, cfg.allowed_ip)
    log.info("엔진 통로: 횟수 한도 %s", ", ".join(
        f"{LIMIT_NAMES[kind]} {cfg.limits[kind][0]}건/{cfg.limits[kind][1]}초" for kind in LIMITS))
    changed = [LIMIT_NAMES[kind] for kind in LIMITS if cfg.limits[kind] != LIMITS[kind]]
    if changed:
        log.warning("엔진 통로: 횟수 한도가 정한 기본값과 다름(%s)", ", ".join(changed))
    if cfg.exempt_state == "ok":
        log.info("엔진 통로: 예외 계정 %d개(owner는 목록과 상관없이 바꾸지 않음)", len(cfg.exempt))
    elif cfg.exempt_state == "empty":
        log.warning("엔진 통로: 예외 계정 목록이 비어 있음. owner 말고는 모두 정지 대상이 될 수 있음")
    else:
        why = "없어" if cfg.exempt_state == "missing" else "형식이 틀려"
        log.error("엔진 통로: 예외 계정 목록(MSG_ENGINE_EXEMPT_USERS)이 %s 정지·복구 요청은 받지 않음. "
                  "알림과 조회는 받음", why)
    return server
