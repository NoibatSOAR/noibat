"""저장 계층. 서버(server.py)는 이 인터페이스만 부른다.

메모리판(MemoryStore)은 DB 없이 돌려 보는 용도다. 실제로 쓸 때는 메신저 DB(db/schema.sql)를
쓰는 MariaDBStore다. 표와 열 이름은 db/schema.sql을 따랐다
(users, rooms, room_members, messages). 권한 판단(누가 무엇을 해도 되는가)은 서버가 하고,
저장 계층은 DB가 스스로 지키는 규칙(첫 가입자 owner, owner 강등 금지, 1:1 방 조합 하나,
읽은 번호는 늘기만 함, 발신자는 현재 구성원, 관제·1:1 방 익명 발신 거부)만 똑같이 흉내 낸다.
MariaDB판은 store_mariadb.py에 있다.
"""

from __future__ import annotations

from dataclasses import dataclass, field, replace
from datetime import datetime, timezone
from typing import Protocol

GENERAL = "general"  # 일반 방. 승인되면 자동으로 들어감
SOC = "soc"          # 관제 방. 구성원은 owner·admin만 바꿈
SYSTEM_ROOMS = {GENERAL: "일반", SOC: "관제"}


class StoreError(Exception):
    """DB 제약 위반에 해당하는 오류. code는 서버가 클라이언트에 그대로 돌려준다."""

    def __init__(self, code: str, message: str):
        super().__init__(message)
        self.code = code
        self.message = message


@dataclass(frozen=True)
class User:
    username: str
    display_name: str
    password_hash: str
    role: str    # owner | admin | user
    status: str  # pending | active | disabled


@dataclass(frozen=True)
class Room:
    room_code: str
    room_name: str | None
    room_type: str  # system | private | dm
    dm_low: str | None = None
    dm_high: str | None = None


@dataclass(frozen=True)
class Message:
    message_id: int
    room_code: str
    actor_username: str | None  # 실제 세션 계정. 인증 없는 연결이면 None
    claimed_sender: str | None  # 메시지에 적혀 온 보낸 사람 이름
    body: str                   # 원문. 수정·삭제 없음
    kind: str                   # chat | alert
    created_at: datetime


@dataclass
class RoomSummary:
    room: Room
    last_read_message_id: int
    unread: int
    members: list[str] = field(default_factory=list)


def sort_rooms(rooms: list[RoomSummary]) -> list[RoomSummary]:
    order = {GENERAL: 0, SOC: 1}
    return sorted(rooms, key=lambda s: (order.get(s.room.room_code, 2), s.room.room_type,
                                        s.room.room_name or ""))


def room_code_for(number: int) -> str:
    # 사람이 만드는 방(private·dm)의 식별 코드는 만든 순서대로 r1, r2, r3 … 이다.
    # 코드는 비밀이 아니다. 방의 기록을 내줄지는 서버가 정한다.
    return f"r{number}"


class Store(Protocol):
    async def ensure_system_rooms(self) -> list[str]: ...
    async def create_user(self, username: str, display_name: str, password_hash: str) -> User: ...
    async def get_user(self, username: str) -> User | None: ...
    async def list_users(self) -> list[User]: ...
    async def approve_user(self, username: str) -> User: ...
    async def set_user_status(self, username: str, status: str) -> User: ...
    async def set_user_role(self, username: str, role: str) -> User: ...
    async def get_room(self, room_code: str) -> Room | None: ...
    async def list_rooms_for(self, username: str) -> list[RoomSummary]: ...
    async def is_member(self, room_code: str, username: str) -> bool: ...
    async def room_members(self, room_code: str) -> list[str]: ...
    async def create_private_room(self, name: str, creator: str) -> Room: ...
    async def open_dm(self, a: str, b: str) -> Room: ...
    async def add_member(self, room_code: str, username: str) -> None: ...
    async def remove_member(self, room_code: str, username: str) -> None: ...
    async def add_message(self, room_code: str, actor: str | None, claimed: str | None,
                          body: str, kind: str = "chat") -> Message: ...
    async def history(self, room_code: str, before: int | None, limit: int) -> list[Message]: ...
    async def mark_read(self, room_code: str, username: str, message_id: int) -> int: ...


class MemoryStore:
    """DB 없이 돌려 보기 위한 메모리판. 서버를 끄면 모두 사라진다."""

    def __init__(self) -> None:
        self.users: dict[str, User] = {}
        self.rooms: dict[str, Room] = {}
        # (room_code, username) -> [is_member, last_read_message_id]
        self.members: dict[tuple[str, str], list[int]] = {}
        self.messages: list[Message] = []
        self._room_seq = 0

    # --- 방 준비 ---
    async def ensure_system_rooms(self) -> list[str]:
        created = []
        for code, name in SYSTEM_ROOMS.items():
            if code not in self.rooms:
                self.rooms[code] = Room(code, name, "system")
                created.append(code)
        return created

    # --- 계정 ---
    async def create_user(self, username, display_name, password_hash):
        if username in self.users:
            raise StoreError("username_taken", "이미 있는 아이디입니다.")
        first = not self.users  # DB의 first_owner 트리거와 같은 규칙
        user = User(username, display_name, password_hash,
                    "owner" if first else "user", "active" if first else "pending")
        self.users[username] = user
        if first:
            self._join(GENERAL, username)
        return user

    async def get_user(self, username):
        return self.users.get(username)

    async def list_users(self):
        return sorted(self.users.values(), key=lambda u: u.username)

    async def approve_user(self, username):
        user = self._need_user(username)
        user = replace(user, status="active")
        self.users[username] = user
        self._join(GENERAL, username)  # 승인과 일반 방 등록은 한 번에
        return user

    async def set_user_status(self, username, status):
        user = self._need_user(username)
        if user.role == "owner" and status != "active":
            raise StoreError("owner_protected", "owner는 막을 수 없습니다.")
        user = replace(user, status=status)
        self.users[username] = user
        return user

    async def set_user_role(self, username, role):
        user = self._need_user(username)
        if user.role == "owner" and role != "owner":
            raise StoreError("owner_protected", "owner는 강등할 수 없습니다.")
        if role == "owner":
            raise StoreError("owner_protected", "owner는 한 명뿐입니다.")
        user = replace(user, role=role)
        self.users[username] = user
        return user

    # --- 방 ---
    async def get_room(self, room_code):
        return self.rooms.get(room_code)

    async def list_rooms_for(self, username):
        out = []
        for (code, name), (is_member, last_read) in self.members.items():
            if name != username or not is_member:
                continue
            room = self.rooms[code]
            unread = sum(1 for m in self.messages
                         if m.room_code == code and m.message_id > last_read)
            out.append(RoomSummary(room, last_read, unread, await self.room_members(code)))
        return sort_rooms(out)

    async def is_member(self, room_code, username):
        row = self.members.get((room_code, username))
        return bool(row and row[0])

    async def room_members(self, room_code):
        return sorted(u for (c, u), row in self.members.items() if c == room_code and row[0])

    async def create_private_room(self, name, creator):
        self._room_seq += 1
        room = Room(room_code_for(self._room_seq), name, "private")
        self.rooms[room.room_code] = room
        self._join(room.room_code, creator)
        return room

    async def open_dm(self, a, b):
        low, high = sorted((a, b))  # ascii_bin 오름차순과 같음(아이디는 ASCII만)
        for room in self.rooms.values():
            if room.room_type == "dm" and room.dm_low == low and room.dm_high == high:
                return room
        self._room_seq += 1
        room = Room(room_code_for(self._room_seq), None, "dm", low, high)
        self.rooms[room.room_code] = room
        self._join(room.room_code, low)
        self._join(room.room_code, high)
        return room

    async def add_member(self, room_code, username):
        self._join(room_code, username)

    async def remove_member(self, room_code, username):
        row = self.members.get((room_code, username))
        if row:
            row[0] = 0  # 지우지 않고 is_member=0. 과거 발신 기록 보존

    # --- 메시지 ---
    async def add_message(self, room_code, actor, claimed, body, kind="chat"):
        if actor is not None:
            # DB의 check_actor 트리거: 발신 계정은 지금 그 방의 활성 구성원이어야 함
            user = self.users.get(actor)
            if not (await self.is_member(room_code, actor) and user and user.status == "active"):
                raise StoreError("not_member", "이 방의 구성원만 보낼 수 있습니다.")
        if kind == "chat" and (claimed is None or (room_code == SOC and actor is None)):
            raise StoreError("bad_sender", "보낸 사람이 올바르지 않습니다.")
        if actor is None and self.rooms[room_code].room_type == "dm":
            # DB의 check_actor 트리거: 1:1 방은 익명 발신 거부
            raise StoreError("forbidden", "1:1 대화는 로그인해야 보낼 수 있습니다.")
        if kind == "alert" and (room_code != SOC or actor is not None or claimed is not None):
            raise StoreError("bad_alert", "알림은 관제 방에만, 발신 칸 없이 씁니다.")
        msg = Message(len(self.messages) + 1, room_code, actor, claimed, body, kind,
                      datetime.now(timezone.utc))
        self.messages.append(msg)
        return msg

    async def history(self, room_code, before, limit):
        rows = [m for m in self.messages
                if m.room_code == room_code and (before is None or m.message_id < before)]
        return rows[-limit:]

    async def mark_read(self, room_code, username, message_id):
        row = self.members.get((room_code, username))
        if not row or not row[0]:
            raise StoreError("not_member", "이 방의 구성원이 아닙니다.")
        if not any(m.message_id == message_id and m.room_code == room_code for m in self.messages):
            raise StoreError("no_message", "이 방에 그런 메시지가 없습니다.")
        row[1] = max(row[1], message_id)  # 늘기만 함
        return row[1]

    # --- 내부 ---
    def _need_user(self, username):
        user = self.users.get(username)
        if not user:
            raise StoreError("no_user", "없는 계정입니다.")
        return user

    def _join(self, room_code, username):
        row = self.members.get((room_code, username))
        if row:
            row[0] = 1
        else:
            self.members[(room_code, username)] = [1, 0]
