"""
main.py — FastAPI microservice for ML-based book recommendations.

Endpoints:
  GET  /              → health check
  GET  /recommend/{userId}?limit=8   → SVD recommendations for a user
  POST /retrain       → force model retrain (call after new ratings arrive)
  GET  /status        → model training status
"""
from contextlib import asynccontextmanager

from fastapi import FastAPI, HTTPException
from fastapi.middleware.cors import CORSMiddleware

from recommender import recommender


@asynccontextmanager
async def lifespan(app: FastAPI):
    """Train the model when the service starts."""
    print("[ML Service] Starting — training SVD model…")
    recommender.train()
    print("[ML Service] Ready.")
    yield


app = FastAPI(
    title="PageTurn ML Recommendation Service",
    description="SVD collaborative filtering recommendations",
    version="1.0.0",
    lifespan=lifespan,
)

app.add_middleware(
    CORSMiddleware,
    allow_origins=["http://localhost:8000", "http://127.0.0.1:8000"],
    allow_methods=["*"],
    allow_headers=["*"],
)


# ────────────────────────────────────────────
#  Routes
# ────────────────────────────────────────────

@app.get("/")
def health():
    return {
        "service": "PageTurn ML Recommendations",
        "status": "ok",
        "model_ready": recommender.is_ready(),
    }


@app.get("/status")
def status():
    return {
        "model_ready": recommender.is_ready(),
        "algorithm": "SVD (Singular Value Decomposition)",
        "description": (
            "Collaborative filtering — learns hidden patterns of taste "
            "from (user, book, rating) data. Same algorithm as the Netflix Prize winner."
        ),
    }


@app.get("/recommend/{user_id}")
def recommend(user_id: int, limit: int = 8):
    """
    Return ML-based book recommendations for the given user.

    - Trains on all reading_session rows (explicit ratings + implicit completion %).
    - Excludes books the user already has a session for.
    - Falls back to popularity ranking for cold-start users.
    """
    if limit < 1 or limit > 50:
        raise HTTPException(status_code=400, detail="limit must be between 1 and 50")

    try:
        books = recommender.recommend(user_id=user_id, limit=limit)
    except Exception as e:
        raise HTTPException(status_code=500, detail=str(e))

    return {
        "user_id": user_id,
        "algorithm": "SVD" if recommender._pred_matrix is not None else "popularity_fallback",
        "count": len(books),
        "books": [
            {
                "id":             b["id"],
                "name":           b["name"],
                "author":         b["author"],
                "genre":          b["genre"],
                "price":          float(b["price"]) if b["price"] else None,
                "stock":          b["stock"],
                "image":          b["image"],
                "page_count":     b["page_count"],
                "published_year": b["published_year"],
                "ml_score":       b.get("ml_score"),
            }
            for b in books
        ],
    }


@app.post("/retrain")
def retrain():
    """Force model retrain. Call this after bulk new ratings are added."""
    import threading
    thread = threading.Thread(target=recommender.train, daemon=True)
    thread.start()
    return {"message": "Retraining started in background."}
