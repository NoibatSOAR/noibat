"""Noibat 사내 메신저 서버. Python 3.12 + websockets.

한 포트(기본 8080)에서 두 가지를 한다.
  - HTTP GET: 웹 화면 파일(static/)을 내준다. 그 밖의 경로는 404.
  - /ws: 웹소켓. 가입·로그인·방·메시지는 모두 이 소켓의 JSON 메시지로 한다.
    (websockets는 HTTP 요청 본문을 받지 않아서 로그인도 소켓으로 한다)

요청은 {type, id, ...}, 응답은 {re, ok, data | error, message} 형식의 JSON이다.
의도된 취약점은 `intentional-vuln:` 주석이 붙은 곳뿐이다.
방 기록(history)은 요청 한 번에 HISTORY_MAX건까지만 나가고, 속하지 않은 방의 기록을 받아 간
계정과 주소는 HISTORY_WAIT초 동안 같은 요청이 거절된다(op_history).
"""

from __future__ import annotations

import argparse
import asyncio
import itertools
import json
import logging
import os
import re
import secrets
import time
from dataclasses import dataclass
from pathlib import Path
from types import SimpleNamespace

from websockets.asyncio.server import ServerConnection, serve
from websockets.datastructures import Headers
from websockets.exceptions import ConnectionClosed
from websockets.http11 import Request, Response

import engine_api
from passwords import DUMMY_HASH, hash_password, verify_password
from socketlog import SocketLog
from store import GENERAL, SOC, MemoryStore, Store, StoreError

log = logging.getLogger("messenger")

BASE = Path(__file__).resolve().parent
STATIC = {
    "/": ("index.html", "text/html; charset=utf-8"),
    "/app.js": ("app.js", "text/javascript; charset=utf-8"),
    "/app.css": ("app.css", "text/css; charset=utf-8"),
}
# 화면 글꼴(Pretendard, SIL OFL 1.1). 파일이 없으면 그 경로만 404가 되고 화면은 기기 글꼴로 보인다.
FONTS = {f"/fonts/Pretendard-{w}.woff2": f"fonts/Pretendard-{w}.woff2"
         for w in ("Regular", "Medium", "SemiBold", "Bold")}
USERNAME_RE = re.compile(r"[a-z0-9_]{3,32}")
CONTROL_RE = re.compile(r"[\x00-\x1f\x7f]")
HOST_RE = re.compile(r"[A-Za-z0-9.\-:\[\]]{1,100}")
MAX_BODY = 4000
SESSION_SECONDS = int(os.environ.get("MSG_SESSION_HOURS", "12")) * 3600
AUTH_OPS = {"signup", "login", "resume", "logout", "ping"}
ADMIN_ROLES = {"owner", "admin"}
# 방 기록 요청 한 번에 내주는 대화 수의 상한, 그리고 속하지 않은 방의 기록을 내준 뒤 같은 계정·주소의
# 다음 요청을 거절하는 시간(초, 0이면 끔).
HISTORY_MAX = int(os.environ.get("MSG_HISTORY_MAX", "20"))
HISTORY_WAIT = float(os.environ.get("MSG_HISTORY_WAIT_SECONDS", "30"))
MAX_ID = 2 ** 63 - 1


class AppError(Exception):
    def __init__(self, code: str, message: str):
        super().__init__(message)
        self.code = code
        self.message = message


@dataclass
class Conn:
    ws: ServerConnection
    cid: str
    ip: str
    port: int
    username: str | None = None
    token: str | None = None
    no_token_logged: bool = False
    closing: bool = False  # 정지·차단으로 닫는 중. 이 연결이 보내는 요청은 더 받지 않는다


def clean_text(value, field: str, max_len: int) -> str:
    if not isinstance(value, str):
        raise AppError("bad_request", f"{field} 항목이 없습니다.")
    value = value.strip()
    if not value or len(value) > max_len or CONTROL_RE.search(value):
        raise AppError("bad_request", f"{field}: 1~{max_len}자로 입력해 주세요.")
    return value


class Messenger:
    def __init__(self, store: Store, socket_log: SocketLog,
                 history_max: int = HISTORY_MAX, history_wait: float = HISTORY_WAIT):
        self.store = store
        self.slog = socket_log
        self.history_max = max(1, history_max)
        self.history_wait = max(0.0, history_wait)
        self.history_hold: dict[tuple[str, str], float] = {}  # (종류, 계정 또는 주소) -> 풀리는 시각
        self.conns: dict[str, Conn] = {}
        self.sessions: dict[str, tuple[str, float]] = {}  # token -> (username, 만료 시각)
        self._ids = itertools.count(1)
        self.static = {path: ((BASE / "static" / name).read_bytes(), ctype, "no-store")
                       for path, (name, ctype) in STATIC.items()}
        for path, name in FONTS.items():
            file = BASE / "static" / name
            if file.is_file():
                self.static[path] = (file.read_bytes(), "font/woff2", "public, max-age=604800")
            else:
                log.warning("글꼴 파일이 없어 기기 글꼴로 보입니다: static/%s", name)
        self.ops = {
            "ping": self.op_ping, "signup": self.op_signup, "login": self.op_login,
            "resume": self.op_resume, "logout": self.op_logout,
            "rooms": self.op_rooms, "users": self.op_users,
            "history": self.op_history, "send": self.op_send, "read": self.op_read,
            "room_create": self.op_room_create, "invite": self.op_invite,
            "leave": self.op_leave, "dm_open": self.op_dm_open,
            "approve": self.op_approve, "set_status": self.op_set_status,
            "set_role": self.op_set_role, "soc_member": self.op_soc_member,
        }

    async def start(self) -> None:
        created = await self.store.ensure_system_rooms()
        if created:
            self.slog.write("system_rooms_created", rooms=created)
            log.info("시스템 방을 만들었습니다: %s", ", ".join(created))

    @staticmethod
    def is_open_room(room) -> bool:
        """의도된 취약점이 통하는 방인가. 일반 방과 사람이 만든 비공개 방이 해당한다.
        관제 방과 1:1 방은 구성원만 쓸 수 있다(DB 제약도 같음)."""
        return room.room_type == "private" or room.room_code == GENERAL

    # ------------------------------------------------------------------ HTTP
    def process_request(self, connection: ServerConnection, request: Request):
        path = request.path.split("?", 1)[0]
        if path == "/ws":
            return None  # 웹소켓 핸드셰이크로 진행
        if path not in self.static:
            return connection.respond(404, "Not Found\n")
        body, ctype, cache = self.static[path]
        host = request.headers.get("Host", "")
        ws_src = f" ws://{host}" if HOST_RE.fullmatch(host) else ""
        headers = Headers({
            "Content-Type": ctype,
            "Content-Length": str(len(body)),
            "Cache-Control": cache,
            "X-Content-Type-Options": "nosniff",
            "Referrer-Policy": "no-referrer",
            "Content-Security-Policy": (
                "default-src 'self'; connect-src 'self'" + ws_src +
                "; frame-ancestors 'none'; base-uri 'none'; form-action 'none'"),
        })
        return Response(200, "OK", headers, body)

    # ------------------------------------------------------------- 웹소켓
    async def handler(self, ws: ServerConnection) -> None:
        ip, port = ws.remote_address[:2]
        conn = Conn(ws, f"c{next(self._ids)}", ip, port)
        self.conns[conn.cid] = conn
        # intentional-vuln: 인증 없는 소켓 접속(CWE-306). 고치지 말 것.
        # 로그인하지 않은 연결에서도 history·send가 처리된다(is_open_room이 참인 방에서만).
        self.slog.write("connect", conn, path=ws.request.path.split("?", 1)[0],
                        origin=ws.request.headers.get("Origin"))
        try:
            async for raw in ws:
                await self.dispatch(conn, raw)
        except ConnectionClosed:
            pass
        finally:
            self.conns.pop(conn.cid, None)
            self.slog.write("disconnect", conn)

    async def dispatch(self, conn: Conn, raw) -> None:
        if conn.closing:
            # 정지·차단된 계정의 연결. 닫히기 전까지 로그인 없는 연결처럼 계속 쓰지 못하게 요청을 버린다.
            # (새로 붙는 로그인 없는 연결은 위의 intentional-vuln대로 그대로 받는다.)
            return
        rid = None
        try:
            if not isinstance(raw, str):
                raise AppError("bad_request", "텍스트 JSON만 받습니다.")
            try:
                msg = json.loads(raw)
            except ValueError:
                raise AppError("bad_request", "JSON이 아닙니다.") from None
            if not isinstance(msg, dict) or not isinstance(msg.get("type"), str):
                raise AppError("bad_request", "type이 있는 JSON 객체를 보냅니다.")
            rid = msg.get("id")
            op = self.ops.get(msg["type"])
            if op is None:
                raise AppError("unknown_type", "모르는 type입니다.")
            if conn.username is not None:
                await self.current_user(conn)  # 승인 취소·차단된 세션은 여기서 끊김
            if conn.username is None and msg["type"] not in AUTH_OPS and not conn.no_token_logged:
                conn.no_token_logged = True
                # 탐지 룰이 읽는 기록. 요청을 그대로 처리할 때도 남긴다.
                self.slog.write("connect_no_token", conn, op=msg["type"], allowed=True)
            data = await op(conn, msg)
            reply = {"re": rid, "ok": True, "data": data or {}}
        except (AppError, StoreError) as e:
            reply = {"re": rid, "ok": False, "error": e.code, "message": e.message}
        except Exception:
            log.exception("처리 중 오류 (%s)", conn.cid)
            reply = {"re": rid, "ok": False, "error": "server_error", "message": "서버 오류입니다."}
        await self.send_json(conn, reply)

    async def send_json(self, conn: Conn, payload: dict) -> None:
        try:
            await conn.ws.send(json.dumps(payload, ensure_ascii=False))
        except ConnectionClosed:
            pass

    # ------------------------------------------------------------- 도우미
    async def current_user(self, conn: Conn):
        user = await self.store.get_user(conn.username) if conn.username else None
        if user is None or user.status != "active":
            self.sessions.pop(conn.token, None)
            conn.username = conn.token = None
            return None
        return user

    async def need_user(self, conn: Conn):
        user = await self.current_user(conn)
        if user is None:
            raise AppError("login_required", "로그인이 필요합니다.")
        return user

    async def need_admin(self, conn: Conn):
        user = await self.need_user(conn)
        if user.role not in ADMIN_ROLES:
            raise AppError("forbidden", "소유자와 관리자만 할 수 있습니다.")
        return user

    async def need_room(self, msg: dict):
        code = msg.get("room")
        room = await self.store.get_room(code) if isinstance(code, str) else None
        if room is None:
            raise AppError("no_room", "없는 방입니다.")
        return room

    async def need_target(self, msg: dict, hide_owner: bool = False):
        """hide_owner: owner 자신이 아닌 사람(admin 포함)이 부르면 owner를 없는 계정처럼 다룬다.
        owner는 엔진이 정지하지 않는 복구용 계정이라 누구인지 다른 계정에 드러내지 않는다.
        admin도 정지 대상이고 owner를 바꿀 수 있는 기능이 없어서 admin에게도 숨긴다."""
        name = msg.get("username")
        user = await self.store.get_user(name) if isinstance(name, str) else None
        if user is None or (hide_owner and user.role == "owner"):
            raise AppError("no_user", "없는 계정입니다.")
        return user

    @staticmethod
    def me(user) -> dict:
        return {"username": user.username, "display_name": user.display_name,
                "role": user.role, "status": user.status}

    @staticmethod
    def message_json(m) -> dict:
        sender = m.claimed_sender if m.kind == "chat" else "Noibat 대응 엔진"
        return {"id": m.message_id, "room": m.room_code, "kind": m.kind,
                "sender": sender, "body": m.body, "ts": m.created_at.isoformat()}

    def bind(self, conn: Conn, user, token: str) -> None:
        conn.username, conn.token = user.username, token
        conn.no_token_logged = False

    async def push_users(self, usernames, payload: dict) -> None:
        targets = set(usernames)
        for conn in list(self.conns.values()):
            if conn.username in targets:
                await self.send_json(conn, payload)

    async def push_admins(self, payload: dict) -> None:
        admins = [u.username for u in await self.store.list_users()
                  if u.role in ADMIN_ROLES and u.status == "active"]
        await self.push_users(admins, payload)

    async def broadcast(self, room_code: str, payload: dict) -> None:
        # 실시간 전달은 지금 그 방의 구성원에게만(관제 방 포함 모든 방)
        await self.push_users(await self.store.room_members(room_code), payload)

    # 계정의 로그인을 끊는 일을 둘로 나눴다. 앞은 기다리는 곳이 없고, 뒤는 상대가 연결을 닫아 줄 때까지
    # 연결마다 최대 10초(websockets의 close_timeout 기본값)를 기다릴 수 있다.
    def _detach_sessions(self, username: str) -> list[Conn]:
        """그 계정의 로그인을 이 자리에서 무효로 만든다(await 없음). 로그인 토큰을 모두 지우고, 그 계정의
        연결에서 로그인 정보를 지우고 닫는 중으로 표시한다. 닫아야 할 연결들을 돌려준다."""
        for token, (name, _) in list(self.sessions.items()):
            if name == username:
                del self.sessions[token]
        detached = []
        for conn in list(self.conns.values()):
            if conn.username == username:
                conn.username = conn.token = None
                conn.closing = True
                detached.append(conn)
        return detached

    async def _close_kicked(self, conns: list[Conn], reason: str) -> None:
        """끊긴 연결에 알리고 닫는다."""
        for conn in conns:
            await self.send_json(conn, {"type": "kicked", "reason": reason})
            await conn.ws.close(4001, "session ended")

    async def kick(self, username: str, reason: str) -> None:
        # 관리자 화면의 정지가 쓰는 길. 닫히는 것까지 기다린 뒤 돌아온다(전과 같음).
        await self._close_kicked(self._detach_sessions(username), reason)

    # 엔진 통로의 정지·복구. 누구를 바꿔도 되는지(owner·예외 계정·승인 전 거절)는 engine_api.py가 판단하고,
    # 여기는 바꾸는 일만 한다.
    async def engine_change_status(self, username: str, status: str, peer) -> list[Conn]:
        """DB를 바꾸고, 정지라면 그 계정의 로그인을 그 자리에서 무효로 만들고, set_status 줄을 남긴다.
        연결을 닫는 일은 하지 않고 닫아야 할 연결들을 돌려준다(after_status_change가 뒤에서 닫는다)."""
        await self.store.set_user_status(username, status)
        closing = self._detach_sessions(username) if status == "disabled" else []
        # 관리자가 바꿨을 때와 같은 칸(conn, src_ip, src_port, user)을 쓰되 웹소켓 연결과 계정이 없으므로
        # 둘은 null, 주소는 엔진의 것이다. 누가 했는지는 actor 칸으로 구분한다.
        origin = SimpleNamespace(cid=None, ip=peer[0], port=peer[1], username=None)
        self.slog.write("set_status", origin, actor="engine", target=username, status=status)
        return closing

    async def after_status_change(self, closing: list[Conn]) -> None:
        """엔진에 답한 뒤에 이어서 하는 일: 끊긴 연결마다 알리고 닫기, 관리자 화면의 계정 목록 갱신.
        한 연결이 늦게 닫혀도 다른 연결과 목록 갱신이 밀리지 않게 한꺼번에 돌린다."""
        results = await asyncio.gather(*(self._close_kicked([conn], "disabled") for conn in closing),
                                       self.push_admins({"type": "users_changed"}), return_exceptions=True)
        failed = [r for r in results if isinstance(r, Exception)]
        if failed:
            raise failed[0]

    # ------------------------------------------------------- 계정과 세션
    async def op_ping(self, conn, msg):
        return {"pong": True}

    async def op_signup(self, conn, msg):
        username = msg.get("username")
        if not isinstance(username, str) or not USERNAME_RE.fullmatch(username):
            raise AppError("bad_request", "아이디는 영문 소문자, 숫자, 밑줄(_)로 3~32자여야 합니다.")
        display_name = clean_text(msg.get("display_name"), "이름", 64)
        password = msg.get("password")
        if not isinstance(password, str) or not 8 <= len(password) <= 128:
            raise AppError("bad_request", "비밀번호는 8자 이상 128자 이하로 입력해 주세요.")
        if await self.store.get_user(username):
            raise AppError("username_taken", "이미 사용 중인 아이디입니다.")
        pw_hash = await asyncio.to_thread(hash_password, password)
        user = await self.store.create_user(username, display_name, pw_hash)
        self.slog.write("signup", conn, target=user.username, role=user.role, status=user.status)
        if user.status == "pending":
            await self.push_admins({"type": "users_changed"})
        return {"username": user.username, "role": user.role, "status": user.status}

    async def op_login(self, conn, msg):
        username, password = msg.get("username"), msg.get("password")
        if not isinstance(username, str) or not isinstance(password, str):
            raise AppError("bad_request", "아이디와 비밀번호를 보냅니다.")
        user = await self.store.get_user(username)
        ok = await asyncio.to_thread(verify_password, password[:128],
                                     user.password_hash if user else DUMMY_HASH)
        if not (user and ok):
            self.slog.write("login_fail", conn, target=username[:32], reason="bad_credentials")
            raise AppError("bad_credentials", "아이디 또는 비밀번호가 올바르지 않습니다.")
        if user.status != "active":
            self.slog.write("login_fail", conn, target=username, reason=user.status)
            text = ("관리자의 가입 승인을 기다리고 있습니다." if user.status == "pending"
                    else "이용이 정지된 계정입니다. 관리자에게 문의해 주세요.")
            raise AppError(user.status, text)
        token = secrets.token_urlsafe(32)
        self.sessions[token] = (user.username, time.time() + SESSION_SECONDS)
        # 비밀번호를 확인하는 동안 정지됐을 수 있어 계정을 다시 읽는다. 토큰을 먼저 등록해 두면
        # 다시 읽는 동안 온 정지가 그 토큰을 지우므로, 토큰이 남아 있는지도 본다.
        try:
            user = await self.store.get_user(username)
        except BaseException:
            self.sessions.pop(token, None)
            raise
        if user is None or user.status != "active" or token not in self.sessions:
            self.sessions.pop(token, None)
            self.slog.write("login_fail", conn, target=username, reason="disabled")
            raise AppError("disabled", "이용이 정지된 계정입니다. 관리자에게 문의해 주세요.")
        self.bind(conn, user, token)
        self.slog.write("login_ok", conn, method="password")
        return {"token": token, "user": self.me(user)}

    async def op_resume(self, conn, msg):
        token = msg.get("token")
        entry = self.sessions.get(token) if isinstance(token, str) else None
        if entry is None or entry[1] < time.time():
            if entry is not None:
                del self.sessions[token]
            self.slog.write("login_fail", conn, reason="bad_token")
            raise AppError("bad_token", "로그인이 만료되었습니다. 다시 로그인해 주세요.")
        user = await self.store.get_user(entry[0])
        # 계정을 읽는 동안 정지됐으면 토큰이 이미 지워져 있다
        if user is None or user.status != "active" or token not in self.sessions:
            self.sessions.pop(token, None)
            raise AppError("bad_token", "로그인이 만료되었습니다. 다시 로그인해 주세요.")
        self.bind(conn, user, token)
        self.slog.write("login_ok", conn, method="token")
        return {"token": token, "user": self.me(user)}

    async def op_logout(self, conn, msg):
        if conn.token:
            self.sessions.pop(conn.token, None)
            self.slog.write("logout", conn)
        conn.username = conn.token = None
        return {}

    # ------------------------------------------------------------- 조회
    async def op_rooms(self, conn, msg):
        user = await self.need_user(conn)
        users = await self.store.list_users()
        names = {u.username: u.display_name for u in users}
        # owner 자신이 아니면 구성원 목록에서 owner를 뺀다(복구용 계정이 누구인지 드러내지 않음)
        hidden = set() if user.role == "owner" else {u.username for u in users if u.role == "owner"}
        rooms = []
        for s in await self.store.list_rooms_for(user.username):
            r = s.room
            if r.room_type == "dm":
                peer = r.dm_high if r.dm_low == user.username else r.dm_low
                name = names.get(peer, peer)
            else:
                peer, name = None, r.room_name
            rooms.append({"room": r.room_code, "name": name, "type": r.room_type, "peer": peer,
                          "unread": s.unread, "last_read": s.last_read_message_id,
                          "members": [{"username": m, "display_name": names.get(m, m)}
                                      for m in s.members if m not in hidden]})
        return {"rooms": rooms}

    async def op_users(self, conn, msg):
        user = await self.need_user(conn)
        admin = user.role in ADMIN_ROLES
        soc = set(await self.store.room_members(SOC)) if admin else set()
        users = [{"username": u.username, "display_name": u.display_name, "role": u.role,
                  **({"status": u.status, "soc": u.username in soc} if admin else {})}
                 for u in await self.store.list_users()
                 if (user.role == "owner" or u.role != "owner")       # owner는 owner 자신에게만 보임
                 and (admin or u.status == "active")]
        return {"users": users}

    def history_keys(self, conn: Conn, user) -> list[tuple[str, str]]:
        """대기 시간을 거는 단위. 주소는 늘, 로그인했으면 계정도.
        주소에도 거는 이유: 연결을 새로 열거나 로그아웃해서 대기 시간을 피하지 못하게."""
        keys = [("ip", conn.ip)]
        if user is not None:
            keys.append(("user", user.username))
        return keys

    def history_held(self, keys) -> bool:
        now = time.monotonic()
        for key in [k for k, until in self.history_hold.items() if until <= now]:
            del self.history_hold[key]
        return any(k in self.history_hold for k in keys)

    async def op_history(self, conn, msg):
        room = await self.need_room(msg)
        user = await self.current_user(conn)
        member = user is not None and await self.store.is_member(room.room_code, user.username)
        before = msg.get("before")
        before = before if type(before) is int and 0 < before <= MAX_ID else None
        asked = msg.get("limit")
        asked = asked if type(asked) is int and 1 <= asked <= MAX_ID else None
        # 요청 한 번에 history_max건까지. 더 큰 값을 적어도, 안 적어도 history_max건.
        limit = min(asked, self.history_max) if asked else self.history_max
        # 소켓 로그에 남기는 요청 내용: 어디서부터(before, 없으면 가장 최근), 몇 건을 달라고 했는지(limit)
        asked_log = {"before": before, "limit": asked}
        keys = self.history_keys(conn, user)
        if not member:
            if not self.is_open_room(room):
                # 관제 방과 1:1 방은 구성원에게만 기록을 준다(의도된 취약점 아님)
                self.slog.write("history_not_member", conn, room=room.room_code, allowed=False,
                                reason="protected", **asked_log, returned=0)
                raise AppError("forbidden", "이 방의 구성원만 볼 수 있습니다.")
            if self.history_held(keys):
                # 대기 시간: 속하지 않은 방의 기록을 받아 간 계정·주소는 history_wait초 동안 다시 받지 못한다.
                # 구성원 확인을 넣은 것이 아니다. 시간이 지나면 다시 내준다. 자기 방을 보는 요청은 걸리지 않는다.
                self.slog.write("history_not_member", conn, room=room.room_code, allowed=False,
                                reason="wait", **asked_log, returned=0)
                raise AppError("history_wait", "기록 요청이 잠시 제한되었습니다. 잠시 후 다시 시도해 주세요.")
            if self.history_wait > 0:
                # 확인과 등록 사이에 await가 없어야 한다. 있으면 동시에 보낸 요청 여러 개가 함께 통과한다.
                until = time.monotonic() + self.history_wait
                for key in keys:
                    self.history_hold[key] = until
            # intentional-vuln: 구성원이 아닌 요청자에게 방 기록 제공(CWE-862). 고치지 말 것.
            # 구성원인지, 로그인했는지 따지지 않고 기록을 주고 소켓 로그만 남긴다.
        rows = await self.store.history(room.room_code, before, limit + 1)
        messages = [self.message_json(m) for m in rows[-limit:]]
        if not member:
            # returned는 실제로 내준 대화 수
            self.slog.write("history_not_member", conn, room=room.room_code, allowed=True,
                            **asked_log, returned=len(messages))
        return {"room": room.room_code, "has_more": len(rows) > limit, "messages": messages}

    # ------------------------------------------------------------- 메시지
    async def op_send(self, conn, msg):
        room = await self.need_room(msg)
        body = msg.get("body")
        if not isinstance(body, str) or not body.strip() or len(body) > MAX_BODY:
            raise AppError("bad_request", f"메시지는 1~{MAX_BODY}자입니다.")
        claimed = msg.get("sender")
        if claimed is not None:
            claimed = clean_text(claimed, "보낸 사람", 64)
        user = await self.current_user(conn)
        actual = user.display_name if user else None

        open_room = self.is_open_room(room)
        if user is None and not open_room:
            # 관제 방과 1:1 방은 익명 발신 금지(의도된 취약점 아님)
            raise AppError("forbidden", "이 방은 로그인해야 보낼 수 있습니다.")
        if user is not None and not await self.store.is_member(room.room_code, user.username):
            raise AppError("forbidden", "이 방의 구성원이 아닙니다.")
        if open_room:
            # intentional-vuln: 보낸 사람 이름 위조(CWE-345). 고치지 말 것.
            # 메시지에 적혀 온 sender를 확인 없이 보낸 사람으로 저장·표시한다.
            # 실제 세션 계정은 actor_username에 따로 남는다.
            stored_sender = claimed if claimed is not None else (actual or "(알 수 없음)")
        else:
            stored_sender = actual  # 관제 방과 1:1 방은 보낸 사람을 서버가 정함
        if claimed is not None and claimed != actual:
            self.slog.write("sender_mismatch", conn, room=room.room_code, claimed=claimed,
                            actual=actual, allowed=open_room)

        m = await self.store.add_message(room.room_code, user.username if user else None,
                                         stored_sender, body, "chat")
        # 저장이 끝난 메시지 한 건에 한 줄. 원문은 적지 않고 번호로 DB messages와 대조한다.
        # user는 화면에 표시되는 보낸 사람이 아니라 실제 세션 계정이다(인증 없는 연결이면 null).
        self.slog.write("message_sent", conn, user=m.actor_username, room=m.room_code,
                        message_id=m.message_id, kind=m.kind, body_chars=len(m.body))
        out = self.message_json(m)
        await self.broadcast(room.room_code, {"type": "message", "message": out})
        return {"message": out}

    async def op_read(self, conn, msg):
        user = await self.need_user(conn)
        room = await self.need_room(msg)
        mid = msg.get("message_id")
        if not isinstance(mid, int):
            raise AppError("bad_request", "message_id가 필요합니다.")
        last = await self.store.mark_read(room.room_code, user.username, mid)
        return {"room": room.room_code, "last_read": last}

    # 엔진 통로의 계정 조회. 읽기만 하고 아무것도 바꾸지 않는다.
    def session_count(self, username: str) -> int:
        """그 계정의 유효한(만료되지 않은) 로그인 토큰 수. 열린 연결 수와는 다르다:
        한 토큰으로 창을 여러 개 열어도 하나로 세고, 두 번 로그인하면 둘로 센다."""
        now = time.time()
        return sum(1 for name, expires in self.sessions.values() if name == username and expires >= now)

    async def user_summary(self, username: str) -> dict | None:
        user = await self.store.get_user(username)
        if user is None:
            return None
        return {"status": user.status, "role": user.role, "session_count": self.session_count(user.username)}

    # 대응 엔진 알림을 관제 방에 쓰는 자리. 엔진 전용 통로(engine_api.py)가 부른다. 소켓으로는 알림을 쓸 수 없다.
    # 저장과 실시간 전달을 나눈 것은 엔진 통로가 그 사이에 "이미 받은 알림"으로
    # 등록하기 위해서다(전달이 실패해도 같은 알림을 또 저장하지 않게).
    async def save_alert(self, body: str):
        return await self.store.add_message(SOC, None, None, body, "alert")

    async def announce_alert(self, m) -> None:
        await self.broadcast(SOC, {"type": "message", "message": self.message_json(m)})

    async def post_alert(self, body: str) -> dict:
        m = await self.save_alert(body)
        await self.announce_alert(m)
        return self.message_json(m)

    # ------------------------------------------------------------- 방
    async def op_room_create(self, conn, msg):
        user = await self.need_user(conn)
        name = clean_text(msg.get("name"), "방 이름", 64)
        room = await self.store.create_private_room(name, user.username)
        self.slog.write("room_create", conn, room=room.room_code)
        return {"room": room.room_code, "name": room.room_name}

    async def op_invite(self, conn, msg):
        user = await self.need_user(conn)
        room = await self.need_room(msg)
        if room.room_type != "private":
            raise AppError("forbidden", "사람이 만든 방에만 초대할 수 있습니다.")
        if not await self.store.is_member(room.room_code, user.username):
            raise AppError("forbidden", "이 방의 구성원만 초대할 수 있습니다.")
        target = await self.need_target(msg, hide_owner=user.role != "owner")
        if target.status != "active":
            raise AppError("forbidden", "승인된 계정만 초대할 수 있습니다.")
        await self.store.add_member(room.room_code, target.username)
        self.slog.write("invite", conn, room=room.room_code, target=target.username)
        await self.push_users(await self.store.room_members(room.room_code), {"type": "rooms_changed"})
        return {}

    async def op_leave(self, conn, msg):
        user = await self.need_user(conn)
        room = await self.need_room(msg)
        if room.room_type != "private":
            raise AppError("forbidden", "사람이 만든 방만 나갈 수 있습니다.")
        if not await self.store.is_member(room.room_code, user.username):
            raise AppError("forbidden", "이 방의 구성원이 아닙니다.")
        await self.store.remove_member(room.room_code, user.username)
        await self.push_users([user.username, *await self.store.room_members(room.room_code)],
                              {"type": "rooms_changed"})
        return {}

    async def op_dm_open(self, conn, msg):
        user = await self.need_user(conn)
        target = await self.need_target(msg, hide_owner=user.role != "owner")
        if target.username == user.username or target.status != "active":
            raise AppError("forbidden", "승인된 다른 팀원과만 1:1 대화를 할 수 있습니다.")
        room = await self.store.open_dm(user.username, target.username)
        await self.push_users([user.username, target.username], {"type": "rooms_changed"})
        return {"room": room.room_code}

    # ------------------------------------------------------------- 관리
    async def op_approve(self, conn, msg):
        actor = await self.need_admin(conn)
        target = await self.need_target(msg, hide_owner=actor.role != "owner")
        if target.status != "pending":
            raise AppError("bad_request", "승인 대기 중인 계정이 아닙니다.")
        await self.store.approve_user(target.username)
        self.slog.write("approve", conn, target=target.username)
        await self.push_admins({"type": "users_changed"})
        await self.push_users(await self.store.room_members(GENERAL), {"type": "rooms_changed"})
        return {}

    async def op_set_status(self, conn, msg):
        actor = await self.need_admin(conn)
        target = await self.need_target(msg, hide_owner=actor.role != "owner")
        status = msg.get("status")
        if status not in ("active", "disabled") or target.status == "pending":
            raise AppError("bad_request", "승인된 계정을 active 또는 disabled로 바꿉니다.")
        if target.role == "owner" or (target.role == "admin" and actor.role != "owner"):
            raise AppError("forbidden", "이 계정의 상태는 바꿀 수 없습니다.")
        await self.store.set_user_status(target.username, status)
        self.slog.write("set_status", conn, target=target.username, status=status)
        if status == "disabled":
            await self.kick(target.username, "disabled")
        await self.push_admins({"type": "users_changed"})
        return {}

    async def op_set_role(self, conn, msg):
        actor = await self.need_user(conn)
        if actor.role != "owner":
            raise AppError("forbidden", "관리자 지정과 해제는 소유자만 할 수 있습니다.")
        target = await self.need_target(msg)
        role = msg.get("role")
        if role not in ("admin", "user") or target.status != "active":
            raise AppError("bad_request", "승인된 계정을 admin 또는 user로 바꿉니다.")
        updated = await self.store.set_user_role(target.username, role)
        self.slog.write("set_role", conn, target=target.username, role=role)
        await self.push_users([target.username], {"type": "me", "user": self.me(updated)})
        await self.push_admins({"type": "users_changed"})
        return {}

    async def op_soc_member(self, conn, msg):
        actor = await self.need_admin(conn)
        target = await self.need_target(msg, hide_owner=actor.role != "owner")
        action = msg.get("action")
        if action == "add":
            if target.status != "active":
                raise AppError("forbidden", "승인된 계정만 넣을 수 있습니다.")
            await self.store.add_member(SOC, target.username)
        elif action == "remove":
            await self.store.remove_member(SOC, target.username)
        else:
            raise AppError("bad_request", "action은 add 또는 remove입니다.")
        self.slog.write("soc_member", conn, target=target.username, action=action)
        await self.push_users([target.username, *await self.store.room_members(SOC)],
                              {"type": "rooms_changed"})
        return {}


def make_store(kind: str) -> Store:
    if kind == "memory":
        return MemoryStore()
    if kind == "mariadb":
        from store_mariadb import MariaDBStore
        pw_file = os.environ.get("MSG_DB_PASSWORD_FILE", "/etc/noibat-messenger/db-password")
        try:
            password = Path(pw_file).read_text(encoding="utf-8").rstrip("\r\n")
        except OSError as e:
            raise SystemExit(f"DB 비밀번호 파일을 읽을 수 없습니다: {pw_file} ({e.strerror})") from None
        return MariaDBStore(host=os.environ.get("MSG_DB_HOST", "127.0.0.1"),
                            port=int(os.environ.get("MSG_DB_PORT", "3306")),
                            user=os.environ.get("MSG_DB_USER", "messenger"),
                            password=password,
                            database=os.environ.get("MSG_DB_NAME", "messenger"))
    raise SystemExit(f"모르는 저장소: {kind} (memory 또는 mariadb)")


async def main() -> None:
    parser = argparse.ArgumentParser(description="Noibat 사내 메신저 서버")
    parser.add_argument("--host", default=os.environ.get("MSG_HOST", "0.0.0.0"))
    parser.add_argument("--port", type=int, default=int(os.environ.get("MSG_PORT", "8080")))
    parser.add_argument("--store", default=os.environ.get("MSG_STORE", "memory"))
    parser.add_argument("--socket-log", default=os.environ.get("MSG_SOCKET_LOG", str(BASE / "logs" / "socket.log")))
    parser.add_argument("--history-max", type=int, default=HISTORY_MAX,
                        help="방 기록 요청 한 번에 내주는 대화 수의 상한 (MSG_HISTORY_MAX)")
    parser.add_argument("--history-wait", type=float, default=HISTORY_WAIT,
                        help="속하지 않은 방의 기록을 내준 뒤 다음 요청을 거절하는 초, 0이면 끔 (MSG_HISTORY_WAIT_SECONDS)")
    args = parser.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")

    app = Messenger(make_store(args.store), SocketLog(args.socket_log),
                    history_max=args.history_max, history_wait=args.history_wait)
    try:
        await app.start()
    except StoreError as e:
        log.error("시작 실패: %s (%s)", e.message, e.code)
        raise SystemExit(1) from None
    async with serve(app.handler, args.host, args.port, process_request=app.process_request,
                     max_size=64 * 1024, max_queue=32) as server:
        log.info("메신저 서버 시작: http://%s:%d/ (저장소 %s, 소켓 로그 %s)",
                 args.host, args.port, args.store, args.socket_log)
        log.info("방 기록: 요청당 최대 %d건, 속하지 않은 방 요청 뒤 대기 %g초",
                 app.history_max, app.history_wait)
        # 엔진 전용 통로. 채팅과 다른 포트이고, 설정이 없거나 열지 못해도 채팅은 그대로 돈다.
        engine = await engine_api.start_from_env(app, app.slog)
        try:
            await server.serve_forever()
        finally:
            if engine is not None:
                engine.close()


if __name__ == "__main__":
    try:
        asyncio.run(main())
    except KeyboardInterrupt:
        pass
