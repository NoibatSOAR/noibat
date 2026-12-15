"""메신저 DB(MariaDB) 저장 계층. db/schema.sql을 따른다.

- 앱 계정은 열 단위 권한이다. users는 다섯 칸만 SELECT할 수 있어
  `SELECT *`가 안 되므로 칸 이름을 늘 적는다. DELETE 권한은 어디에도 없다.
- role·status는 넣지 않는다(첫 가입자 owner는 DB 트리거가 정함).
- 연결마다 utf8mb4, time_zone +00:00. 모든 값은 매개변수로 바인딩한다.
- DB가 거절하면(SIGNAL 45000, 검사·외래·유일 제약) StoreError로 바꿔 요청을 거절한다.
  DB에 닿지 않을 때도 StoreError(db_unavailable)라 관제·1:1 방 조회 실패는 거절이 된다.
- PyMySQL은 동기 드라이버라 asyncio.to_thread로 부르고, 작은 연결 풀을 둔다.
"""

from __future__ import annotations

import asyncio
import queue
import threading
from datetime import timezone

import pymysql

from store import (GENERAL, SYSTEM_ROOMS, Message, Room, RoomSummary, StoreError, User,
                   room_code_for, sort_rooms)

USER_COLS = "username, display_name, password_hash, role, status"
ROOM_COLS = "room_code, room_name, room_type, dm_low, dm_high"
MSG_COLS = "message_id, room_code, actor_username, claimed_sender, body, kind, created_at"

SIGNAL_TEXT = {  # db/schema.sql 트리거의 MESSAGE_TEXT
    "Cannot demote owner": ("owner_protected", "owner는 강등할 수 없습니다."),
    "Not a participant in this DM": ("forbidden", "1:1 대화의 두 사람만 구성원이 됩니다."),
    "DM requires a sender": ("forbidden", "1:1 대화는 로그인해야 보낼 수 있습니다."),
    "Sender must be an active room member": ("not_member", "이 방의 구성원만 보낼 수 있습니다."),
}


def _user(row) -> User:
    return User(*row)


def _room(row) -> Room:
    return Room(*row)


def _message(row) -> Message:
    mid, room, actor, claimed, body, kind, created = row
    return Message(mid, room, actor, claimed, body, kind, created.replace(tzinfo=timezone.utc))


def translate(e: pymysql.MySQLError) -> StoreError:
    code = e.args[0] if e.args else 0
    text = str(e.args[1]) if len(e.args) > 1 else ""
    if code == 1644:  # ER_SIGNAL_EXCEPTION
        return StoreError(*SIGNAL_TEXT.get(text, ("rejected", "DB가 요청을 거절했습니다.")))
    if code == 1062:
        return StoreError("duplicate", "이미 있는 값입니다.")
    if code in (4025, 1452, 1048):  # 검사 제약, 외래 키, NOT NULL
        return StoreError("rejected", "DB가 요청을 거절했습니다.")
    if code in (1142, 1143):  # 권한 없음: 앱 버그이거나 권한 표와 어긋남
        return StoreError("db_denied", "DB 권한 밖의 요청입니다.")
    return StoreError("db_unavailable", "메신저 DB에 연결할 수 없습니다.")


class MariaDBStore:
    def __init__(self, host: str, port: int, user: str, password: str, database: str,
                 pool_size: int = 4):
        self._params = dict(host=host, port=port, user=user, password=password, database=database,
                            charset="utf8mb4", autocommit=False,
                            init_command="SET time_zone = '+00:00'",
                            connect_timeout=5, read_timeout=10, write_timeout=10)
        self._idle: queue.LifoQueue = queue.LifoQueue()
        self._slots = threading.BoundedSemaphore(pool_size)

    # ------------------------------------------------------------ 연결
    def _get(self):
        try:
            conn = self._idle.get_nowait()
            conn.ping(reconnect=True)  # 다시 붙으면 init_command도 다시 실행됨
            return conn
        except queue.Empty:
            return pymysql.connect(**self._params)

    def _call(self, fn, *args):
        with self._slots:
            conn = None
            try:
                conn = self._get()
                with conn.cursor() as cur:
                    result = fn(conn, cur, *args)
                conn.commit()  # 커밋한 뒤에 돌아감 → 서버는 그다음에 전달
            except BaseException as e:
                if conn is not None:
                    try:
                        conn.rollback()
                    except Exception:
                        conn.close()
                if isinstance(e, pymysql.MySQLError):
                    raise translate(e) from None
                raise
            finally:
                if conn is not None and conn.open:
                    self._idle.put(conn)
            return result

    async def _run(self, fn, *args):
        return await asyncio.to_thread(self._call, fn, *args)

    @staticmethod
    def _join(cur, room_code, username):
        # INSERT ... ON DUPLICATE KEY UPDATE는 키 칸(room_code, username)의 UPDATE 권한까지
        # 요구해서 1143으로 거절된다(로컬 MariaDB 10.3에서 확인). 있으면 is_member=1, 없으면 INSERT.
        cur.execute("UPDATE room_members SET is_member = 1 WHERE room_code = %s AND username = %s",
                    (room_code, username))
        cur.execute("SELECT 1 FROM room_members WHERE room_code = %s AND username = %s",
                    (room_code, username))
        if cur.fetchone() is None:
            cur.execute("INSERT INTO room_members (room_code, username) VALUES (%s, %s)",
                        (room_code, username))

    @staticmethod
    def _insert_room(cur, name, room_type, low=None, high=None, on_duplicate=None):
        """다음 순서 번호(rN)로 방을 만든다. 동시에 같은 번호를 잡아 1062가 나면 다음 번호로 다시."""
        cur.execute("SELECT COALESCE(MAX(CAST(SUBSTRING(room_code, 2) AS UNSIGNED)), 0) + 1 "
                    "FROM rooms WHERE room_code LIKE 'r%'")  # 인자가 없어 % 그대로
        number = int(cur.fetchone()[0])
        # 트랜잭션 안의 SELECT는 같은 스냅숏을 다시 읽으므로, 겹치면 다시 세지 않고 번호를 하나씩 올린다
        for number in range(number, number + 10):
            room = Room(room_code_for(number), name, room_type, low, high)
            try:
                cur.execute("INSERT INTO rooms (room_code, room_name, room_type, dm_low, dm_high) "
                            "VALUES (%s, %s, %s, %s, %s)", (room.room_code, name, room_type, low, high))
                return room, True
            except pymysql.err.IntegrityError as e:
                if e.args[0] != 1062:
                    raise
                if on_duplicate is not None:  # 1:1 방: 같은 두 사람 조합을 누가 먼저 만들었나
                    existing = on_duplicate()
                    if existing is not None:
                        return existing, False
        raise StoreError("retry", "방 번호를 잡지 못했습니다. 다시 시도합니다.")

    @staticmethod
    def _select_user(cur, username):
        cur.execute(f"SELECT {USER_COLS} FROM users WHERE username = %s", (username,))
        row = cur.fetchone()
        return _user(row) if row else None

    # ------------------------------------------------------------ 방 준비
    async def ensure_system_rooms(self):
        def fn(conn, cur):
            cur.execute("SELECT room_code FROM rooms WHERE room_type = 'system'")
            have = {r[0] for r in cur.fetchall()}
            created = []
            for code, name in SYSTEM_ROOMS.items():
                if code not in have:
                    cur.execute("INSERT INTO rooms (room_code, room_name, room_type) "
                                "VALUES (%s, %s, 'system')", (code, name))
                    created.append(code)
            return created
        return await self._run(fn)

    # ------------------------------------------------------------ 계정
    async def create_user(self, username, display_name, password_hash):
        def fn(conn, cur):
            try:
                cur.execute("INSERT INTO users (username, display_name, password_hash) "
                            "VALUES (%s, %s, %s)", (username, display_name, password_hash))
            except pymysql.err.IntegrityError as e:
                if e.args[0] == 1062:
                    if self._select_user(cur, username):
                        raise StoreError("username_taken", "이미 있는 아이디입니다.") from None
                    # 동시에 두 사람이 첫 가입하면 owner 유일 제약에 걸림
                    raise StoreError("retry", "잠시 뒤 다시 가입합니다.") from None
                raise
            user = self._select_user(cur, username)
            if user.role == "owner":
                self._join(cur, GENERAL, username)  # 첫 가입과 일반 방 등록은 한 트랜잭션
            return user
        return await self._run(fn)

    async def get_user(self, username):
        return await self._run(lambda conn, cur: self._select_user(cur, username))

    async def list_users(self):
        def fn(conn, cur):
            cur.execute(f"SELECT {USER_COLS} FROM users ORDER BY username")
            return [_user(r) for r in cur.fetchall()]
        return await self._run(fn)

    async def approve_user(self, username):
        def fn(conn, cur):
            cur.execute("UPDATE users SET status = 'active' WHERE username = %s AND status = 'pending'",
                        (username,))
            user = self._select_user(cur, username)
            if user is None:
                raise StoreError("no_user", "없는 계정입니다.")
            if user.status != "active":
                raise StoreError("bad_request", "승인할 수 없는 계정입니다.")
            self._join(cur, GENERAL, username)  # 승인과 일반 방 등록은 한 트랜잭션
            return user
        return await self._run(fn)

    async def set_user_status(self, username, status):
        def fn(conn, cur):
            user = self._select_user(cur, username)
            if user is None:
                raise StoreError("no_user", "없는 계정입니다.")
            if user.role == "owner" and status != "active":
                raise StoreError("owner_protected", "owner는 막을 수 없습니다.")
            cur.execute("UPDATE users SET status = %s WHERE username = %s", (status, username))
            return self._select_user(cur, username)
        return await self._run(fn)

    async def set_user_role(self, username, role):
        def fn(conn, cur):
            user = self._select_user(cur, username)
            if user is None:
                raise StoreError("no_user", "없는 계정입니다.")
            if user.role == "owner" or role == "owner":
                raise StoreError("owner_protected", "owner는 한 명이고 강등할 수 없습니다.")
            cur.execute("UPDATE users SET role = %s WHERE username = %s", (role, username))
            return self._select_user(cur, username)
        return await self._run(fn)

    # ------------------------------------------------------------ 방
    async def get_room(self, room_code):
        def fn(conn, cur):
            cur.execute(f"SELECT {ROOM_COLS} FROM rooms WHERE room_code = %s", (room_code,))
            row = cur.fetchone()
            return _room(row) if row else None
        return await self._run(fn)

    async def list_rooms_for(self, username):
        def fn(conn, cur):
            cur.execute(
                "SELECT r.room_code, r.room_name, r.room_type, r.dm_low, r.dm_high, "
                "       m.last_read_message_id, "
                "       (SELECT COUNT(*) FROM messages x WHERE x.room_code = r.room_code "
                "          AND x.message_id > m.last_read_message_id) AS unread "
                "FROM room_members m JOIN rooms r ON r.room_code = m.room_code "
                "WHERE m.username = %s AND m.is_member = 1", (username,))
            rows = cur.fetchall()
            cur.execute(
                "SELECT o.room_code, o.username FROM room_members o "
                "JOIN room_members m ON m.room_code = o.room_code "
                "WHERE m.username = %s AND m.is_member = 1 AND o.is_member = 1 "
                "ORDER BY o.username", (username,))
            members: dict[str, list[str]] = {}
            for code, name in cur.fetchall():
                members.setdefault(code, []).append(name)
            return sort_rooms([RoomSummary(_room(r[:5]), int(r[5]), int(r[6]), members.get(r[0], []))
                               for r in rows])
        return await self._run(fn)

    async def is_member(self, room_code, username):
        def fn(conn, cur):
            cur.execute("SELECT is_member FROM room_members WHERE room_code = %s AND username = %s",
                        (room_code, username))
            row = cur.fetchone()
            return bool(row and row[0])
        return await self._run(fn)

    async def room_members(self, room_code):
        def fn(conn, cur):
            cur.execute("SELECT username FROM room_members WHERE room_code = %s AND is_member = 1 "
                        "ORDER BY username", (room_code,))
            return [r[0] for r in cur.fetchall()]
        return await self._run(fn)

    async def create_private_room(self, name, creator):
        def fn(conn, cur):
            room, _ = self._insert_room(cur, name, "private")
            self._join(cur, room.room_code, creator)
            return room
        return await self._run(fn)

    async def open_dm(self, a, b):
        low, high = sorted((a, b))  # 아이디는 ASCII만이라 파이썬 순서 = ascii_bin 순서

        def find(cur, lock=False):
            # lock=True는 스냅숏이 아니라 커밋된 최신 행을 읽는다(남이 방금 만든 방 찾기)
            cur.execute(f"SELECT {ROOM_COLS} FROM rooms WHERE room_type = 'dm' "
                        "AND dm_low = %s AND dm_high = %s" + (" LOCK IN SHARE MODE" if lock else ""),
                        (low, high))
            row = cur.fetchone()
            return _room(row) if row else None

        def fn(conn, cur):
            room = find(cur)
            if room:
                return room
            room, created = self._insert_room(cur, None, "dm", low, high, on_duplicate=lambda: find(cur, lock=True))
            if not created:
                return room  # 같은 조합을 누가 먼저 만듦 → 그 방을 연다
            self._join(cur, room.room_code, low)
            self._join(cur, room.room_code, high)
            return room
        return await self._run(fn)

    async def add_member(self, room_code, username):
        await self._run(lambda conn, cur: self._join(cur, room_code, username))

    async def remove_member(self, room_code, username):
        await self._run(lambda conn, cur: cur.execute(
            "UPDATE room_members SET is_member = 0 WHERE room_code = %s AND username = %s",
            (room_code, username)))

    # ------------------------------------------------------------ 메시지
    async def add_message(self, room_code, actor, claimed, body, kind="chat"):
        def fn(conn, cur):
            cur.execute("INSERT INTO messages (room_code, actor_username, claimed_sender, body, kind) "
                        "VALUES (%s, %s, %s, %s, %s)", (room_code, actor, claimed, body, kind))
            cur.execute(f"SELECT {MSG_COLS} FROM messages WHERE message_id = %s", (cur.lastrowid,))
            return _message(cur.fetchone())
        return await self._run(fn)

    async def history(self, room_code, before, limit):
        def fn(conn, cur):
            if before is None:
                cur.execute(f"SELECT {MSG_COLS} FROM messages WHERE room_code = %s "
                            "ORDER BY message_id DESC LIMIT %s", (room_code, limit))
            else:
                cur.execute(f"SELECT {MSG_COLS} FROM messages WHERE room_code = %s AND message_id < %s "
                            "ORDER BY message_id DESC LIMIT %s", (room_code, before, limit))
            return [_message(r) for r in reversed(cur.fetchall())]
        return await self._run(fn)

    async def mark_read(self, room_code, username, message_id):
        def fn(conn, cur):
            cur.execute("SELECT is_member, last_read_message_id FROM room_members "
                        "WHERE room_code = %s AND username = %s", (room_code, username))
            row = cur.fetchone()
            if not row or not row[0]:
                raise StoreError("not_member", "이 방의 구성원이 아닙니다.")
            cur.execute("SELECT 1 FROM messages WHERE message_id = %s AND room_code = %s",
                        (message_id, room_code))
            if cur.fetchone() is None:
                raise StoreError("no_message", "이 방에 그런 메시지가 없습니다.")
            cur.execute("UPDATE room_members SET last_read_message_id = GREATEST(last_read_message_id, %s) "
                        "WHERE room_code = %s AND username = %s", (message_id, room_code, username))
            return max(int(row[1]), message_id)  # 늘기만 함
        return await self._run(fn)
