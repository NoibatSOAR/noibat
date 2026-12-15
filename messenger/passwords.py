"""비밀번호 저장: PBKDF2-HMAC-SHA256 600000회, 무작위 salt 16바이트.

저장 형식: pbkdf2_sha256$600000$<salt 32 hex>$<hash 64 hex>
한 번에 0.3~1초가 걸리므로 서버는 asyncio.to_thread로 부른다.
"""

import hashlib
import hmac
import re
import secrets

ITERATIONS = 600000
_FORMAT = re.compile(r"pbkdf2_sha256\$600000\$[0-9a-f]{32}\$[0-9a-f]{64}")


def hash_password(password: str) -> str:
    salt = secrets.token_bytes(16)
    digest = hashlib.pbkdf2_hmac("sha256", password.encode("utf-8"), salt, ITERATIONS, 32)
    return f"pbkdf2_sha256${ITERATIONS}${salt.hex()}${digest.hex()}"


def verify_password(password: str, stored: str) -> bool:
    if not _FORMAT.fullmatch(stored):
        return False
    _, _, salt, expected = stored.split("$")
    actual = hashlib.pbkdf2_hmac("sha256", password.encode("utf-8"), bytes.fromhex(salt), ITERATIONS, 32)
    return hmac.compare_digest(actual.hex(), expected)


# 없는 아이디로 로그인할 때도 같은 시간이 걸리게 하는 더미 값
DUMMY_HASH = hash_password(secrets.token_hex(16))
