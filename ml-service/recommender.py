"""
recommender.py — SVD-based collaborative filtering using NumPy + SciPy.

Algorithm: Truncated SVD (same math as scikit-surprise's SVD)
  - Decomposes the user-book rating matrix R ≈ U · Σ · Vt
  - Predicts unknown ratings from latent factor dot products
  - Trained on (user_id, book_id, rating) from reading_session table

Fallback: when a user has no history, returns books sorted by
global popularity (most finished reads / highest average rating).
"""
import threading
import time
from typing import Optional

import numpy as np
import pandas as pd
from scipy.sparse import csr_matrix
from scipy.sparse.linalg import svds

from database import load_ratings, load_books, load_user_book_ids, load_user_genres

# Genre relationship map — mirrors RecommendationService.php::RELATED_GENRES
# When a user reads genre A, books in these related genres get a boost too.
RELATED_GENRES: dict[str, list[str]] = {
    "Fiction":            ["Science Fiction", "Literary Fiction", "Contemporary", "Historical Fiction", "Fantasy"],
    "Science Fiction":    ["Fiction", "Fantasy", "Dystopia", "Thriller", "Speculative Fiction"],
    "Fantasy":            ["Science Fiction", "Fiction", "Adventure", "Mythology", "Young Adult"],
    "Mystery":            ["Thriller", "Crime", "Detective", "Suspense", "Horror"],
    "Thriller":           ["Mystery", "Crime", "Suspense", "Horror", "Action"],
    "Horror":             ["Thriller", "Mystery", "Gothic", "Supernatural"],
    "Romance":            ["Contemporary", "Fiction", "Historical Fiction", "Young Adult"],
    "Historical Fiction": ["Fiction", "History", "Biography", "Adventure", "Classics"],
    "Biography":          ["Memoir", "History", "Self-Help", "Historical Fiction", "Non-Fiction"],
    "Self-Help":          ["Psychology", "Personal Development", "Business", "Memoir", "Non-Fiction"],
    "Psychology":         ["Self-Help", "Science", "Philosophy", "Biography", "Non-Fiction"],
    "Philosophy":         ["Psychology", "History", "Classics", "Literary Fiction", "Non-Fiction"],
    "Classics":           ["Fiction", "Literary Fiction", "Philosophy", "Historical Fiction"],
    "Adventure":          ["Fantasy", "Action", "Science Fiction", "Historical Fiction", "Young Adult"],
    "Young Adult":        ["Fantasy", "Science Fiction", "Fiction", "Romance", "Adventure"],
    "Crime":              ["Mystery", "Thriller", "Detective", "Suspense"],
    "Non-Fiction":        ["Biography", "History", "Self-Help", "Science", "Memoir"],
    "Science":            ["Non-Fiction", "Psychology", "History", "Science Fiction"],
    "History":            ["Non-Fiction", "Biography", "Historical Fiction", "Philosophy"],
    "Memoir":             ["Biography", "Self-Help", "Non-Fiction", "History"],
    "Literary Fiction":   ["Fiction", "Classics", "Philosophy", "Poetry"],
    "Poetry":             ["Literary Fiction", "Classics", "Philosophy"],
    "Dystopia":           ["Science Fiction", "Fantasy", "Thriller", "Fiction"],
    "Graphic Novel":      ["Fiction", "Fantasy", "Science Fiction", "Adventure"],
    "Business":           ["Self-Help", "Biography", "Non-Fiction", "Psychology"],
    "Contemporary":       ["Fiction", "Romance", "Literary Fiction", "Young Adult"],
}


class SVDRecommender:
    def __init__(self):
        # Predicted full rating matrix (users × books)
        self._pred_matrix: Optional[np.ndarray] = None
        # Index mappings
        self._user_index: dict[int, int] = {}   # user_id  → row index
        self._book_index: dict[int, int] = {}   # book_id  → col index
        self._all_book_ids: list[int] = []
        self._book_map: dict[int, dict] = {}    # book_id → book dict
        self._lock = threading.Lock()
        self._trained = False
        self._last_train: float = 0

    # ------------------------------------------------------------------ #
    #  Training                                                           #
    # ------------------------------------------------------------------ #
    def train(self):
        """Load data from DB and (re)train the SVD model."""
        print("[ML] Loading ratings from database…")
        ratings = load_ratings()
        books   = load_books()

        self._book_map = {b["id"]: b for b in books}
        self._all_book_ids = [b["id"] for b in books]

        if len(ratings) < 5:
            print("[ML] Not enough ratings to train SVD — using popularity fallback.")
            with self._lock:
                self._pred_matrix = None
                self._trained = True
                self._last_train = time.time()
            return

        df = pd.DataFrame(ratings)   # columns: user_id, book_id, rating

        # Build index maps
        unique_users = sorted(df["user_id"].unique())
        unique_books = sorted(df["book_id"].unique())
        user_idx = {uid: i for i, uid in enumerate(unique_users)}
        book_idx = {bid: j for j, bid in enumerate(unique_books)}

        n_users = len(unique_users)
        n_books = len(unique_books)

        # Build sparse user-item matrix
        rows = df["user_id"].map(user_idx).values
        cols = df["book_id"].map(book_idx).values
        vals = df["rating"].values.astype(float)
        sparse = csr_matrix((vals, (rows, cols)), shape=(n_users, n_books))

        # Mean-center per user (improves accuracy)
        dense = sparse.toarray()
        mask = dense != 0
        row_sums   = dense.sum(axis=1)
        row_counts = mask.sum(axis=1)
        row_counts = np.where(row_counts == 0, 1, row_counts)
        user_mean  = row_sums / row_counts
        dense_centered = dense - (user_mean[:, np.newaxis] * mask)

        # Truncated SVD — k must be < min(n_users, n_books)
        k = min(50, n_users - 1, n_books - 1)
        if k < 1:
            print("[ML] Matrix too small for SVD — using popularity fallback.")
            with self._lock:
                self._pred_matrix = None
                self._trained = True
                self._last_train = time.time()
            return

        print(f"[ML] Training SVD (k={k}, users={n_users}, books={n_books})…")
        U, sigma, Vt = svds(csr_matrix(dense_centered), k=k)
        pred = np.dot(np.dot(U, np.diag(sigma)), Vt) + user_mean[:, np.newaxis]
        print("[ML] Training complete.")

        with self._lock:
            self._pred_matrix = pred
            self._user_index  = user_idx
            self._book_index  = book_idx
            self._trained     = True
            self._last_train  = time.time()

    def retrain_if_stale(self, max_age_seconds: int = 300):
        """Retrain in a background thread if model is older than max_age_seconds."""
        if not self._trained or (time.time() - self._last_train) > max_age_seconds:
            thread = threading.Thread(target=self.train, daemon=True)
            thread.start()

    # ------------------------------------------------------------------ #
    #  Prediction                                                         #
    # ------------------------------------------------------------------ #
    def recommend(self, user_id: int, limit: int = 8) -> list[dict]:
        """
        Return top-N book recommendations for user_id.
        Uses SVD if trained and user is known; otherwise popularity fallback.
        """
        if not self._trained:
            self.train()  # block until first train

        already_read = load_user_book_ids(user_id)
        candidate_ids = [bid for bid in self._all_book_ids if bid not in already_read]

        with self._lock:
            pred   = self._pred_matrix
            u_idx  = self._user_index
            b_idx  = self._book_index

        if pred is None or user_id not in u_idx:
            return self._popularity_fallback(candidate_ids, limit, user_id)

        row      = u_idx[user_id]
        user_row = pred[row]  # predicted scores for every book in training set

        # Score candidates present in training set; neutral score otherwise
        scored = []
        for bid in candidate_ids:
            if bid in b_idx:
                scored.append((bid, float(user_row[b_idx[bid]])))
            else:
                scored.append((bid, 0.0))

        scored.sort(key=lambda x: x[1], reverse=True)

        result = []
        for book_id, score in scored[:limit]:
            book = self._book_map.get(book_id)
            if book:
                result.append({**book, "ml_score": round(score, 3)})

        return result

    # ------------------------------------------------------------------ #
    #  Fallback                                                           #
    # ------------------------------------------------------------------ #
    def _popularity_fallback(self, candidate_ids: list[int], limit: int, user_id: int = 0) -> list[dict]:
        """
        Genre-aware popularity fallback.
        Books in genres the user has already read are boosted;
        otherwise sorted by global session count.
        """
        all_ratings = load_ratings()
        session_counts: dict[int, int] = {}
        for r in all_ratings:
            bid = r["book_id"]
            session_counts[bid] = session_counts.get(bid, 0) + 1

        # Load the user's preferred genres (most read first)
        preferred_genres: list[str] = []
        if user_id:
            try:
                preferred_genres = load_user_genres(user_id)
            except Exception:
                pass

        # Score: genre rank bonus (5 for top genre, 4 for second, …) + popularity
        # Also add a smaller bonus for books in genres *related* to the user's top genres.
        def score(bid: int) -> float:
            book = self._book_map.get(bid, {})
            genre = book.get("genre", "") or ""
            genre_bonus = 0.0

            if genre and genre in preferred_genres:
                # Exact genre match — heavy boost, higher for top preferences
                rank = preferred_genres.index(genre)
                genre_bonus = max(5.0 - rank, 1.0) * 10
            else:
                # Related genre match — check if this genre is a neighbour of
                # any genre the user already reads
                for i, pref_genre in enumerate(preferred_genres):
                    if genre in RELATED_GENRES.get(pref_genre, []):
                        # Smaller bonus, diminishing for lower-ranked source genres
                        genre_bonus = max((4.0 - i) * 5, 2.0)
                        break  # take the best matching source genre only

            popularity = float(session_counts.get(bid, 0))
            return genre_bonus + popularity

        scored = sorted(candidate_ids, key=score, reverse=True)[:limit]

        return [
            {**self._book_map[bid], "ml_score": None}
            for bid in scored
            if bid in self._book_map
        ]

    def is_ready(self) -> bool:
        return self._trained


# Global singleton
recommender = SVDRecommender()
