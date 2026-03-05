"""
database.py — connects to the same MySQL database as Symfony.
Reads DATABASE_URL from the parent ../.env file.
"""
import re
import os
from pathlib import Path
import mysql.connector

def _parse_database_url() -> dict:
    """Parse Symfony DATABASE_URL into mysql.connector kwargs."""
    env_path = Path(__file__).parent.parent / ".env"
    url = None

    if env_path.exists():
        for line in env_path.read_text().splitlines():
            line = line.strip()
            if line.startswith("DATABASE_URL=") and not line.startswith("#"):
                url = line.split("=", 1)[1].strip().strip('"')
                break

    if not url:
        url = os.getenv("DATABASE_URL", "mysql://root@127.0.0.1:3306/app")

    # mysql://user:pass@host:port/dbname?params
    match = re.match(
        r"mysql://(?P<user>[^:@]+)(?::(?P<password>[^@]*))?@(?P<host>[^:/]+)(?::(?P<port>\d+))?/(?P<database>[^?]+)",
        url,
    )
    if not match:
        raise ValueError(f"Cannot parse DATABASE_URL: {url}")

    return {
        "host":     match.group("host"),
        "port":     int(match.group("port") or 3306),
        "user":     match.group("user"),
        "password": match.group("password") or "",
        "database": match.group("database"),
    }


_DB_CONFIG = _parse_database_url()


def get_connection():
    return mysql.connector.connect(**_DB_CONFIG)


def load_user_genres(user_id: int) -> list[str]:
    """
    Return list of genres the user has read (from their reading sessions),
    ordered by how many books in each genre they have.
    Used to make the popularity fallback genre-aware.
    """
    conn = get_connection()
    cursor = conn.cursor(dictionary=True)
    cursor.execute("""
        SELECT p.genre, COUNT(*) AS cnt
        FROM reading_session rs
        JOIN product p ON p.id = rs.book_id
        WHERE rs.reader_id = %s AND p.genre IS NOT NULL AND p.genre != ''
        GROUP BY p.genre
        ORDER BY cnt DESC
    """, (user_id,))
    rows = cursor.fetchall()
    cursor.close()
    conn.close()
    return [r["genre"] for r in rows]


def load_ratings() -> list[dict]:
    """
    Load all reading sessions as implicit/explicit ratings.
    - If the user gave a rating (1-5), use it directly.
    - Otherwise use completion_percent mapped to 1-5 as implicit feedback.
    Returns list of {user_id, book_id, rating}
    """
    conn = get_connection()
    cursor = conn.cursor(dictionary=True)
    cursor.execute("""
        SELECT
            reader_id   AS user_id,
            book_id,
            rating,
            completion_percent
        FROM reading_session
    """)
    rows = cursor.fetchall()
    cursor.close()
    conn.close()

    result = []
    for row in rows:
        if row["rating"] is not None:
            score = float(row["rating"])          # explicit 1-5
        else:
            # implicit: map 0-100% → 1-4 (lower than explicit to avoid bias)
            score = 1.0 + (float(row["completion_percent"]) / 100.0) * 3.0

        result.append({
            "user_id": int(row["user_id"]),
            "book_id": int(row["book_id"]),
            "rating":  round(score, 2),
        })

    return result


def load_books() -> list[dict]:
    """Load all books (id, name, author, genre, price, stock, image)."""
    conn = get_connection()
    cursor = conn.cursor(dictionary=True)
    cursor.execute("""
        SELECT id, name, author, genre, price, stock, image,
               page_count, published_year
        FROM product
        ORDER BY id
    """)
    rows = cursor.fetchall()
    cursor.close()
    conn.close()
    return rows


def load_user_book_ids(user_id: int) -> set[int]:
    """Return set of book IDs the user already has a session for."""
    conn = get_connection()
    cursor = conn.cursor()
    cursor.execute(
        "SELECT book_id FROM reading_session WHERE reader_id = %s",
        (user_id,)
    )
    ids = {row[0] for row in cursor.fetchall()}
    cursor.close()
    conn.close()
    return ids
