# BookNest 📚

A full-stack online bookstore built with **Symfony 7.4** and a **Python FastAPI** microservice for AI-powered recommendations. Supports three user roles (Admin, Supplier, Customer), a shopping cart, order management, reading session tracking, and role-scoped KPI dashboards.

---

## Tech Stack

| Layer | Technology |
|---|---|
| Backend | PHP 8.2 · Symfony 7.4 |
| ORM | Doctrine ORM 3 + Migrations |
| Auth | Lexik JWT Authentication Bundle |
| Frontend | Twig · Bootstrap 5 · Stimulus / Turbo (UX) |
| ML Service | Python 3.11 · FastAPI · SVD (Scipy) |
| Database | MySQL 8 |
| Dev infra | Docker Compose |

---

## Features

### Roles & Access
- **Customer** — browse, search, read, rate books; cart & checkout; personalised AI recommendations
- **Supplier** — manage their own book catalogue (add / edit / delete); 30 % revenue KPI dashboard
- **Admin** — full platform management; 70 % revenue KPI dashboard with charts

### Bookstore
- Book catalogue with categories, cover images, stock tracking
- Full-text search and genre filtering
- Average star rating computed from reading sessions
- Out-of-stock warnings at checkout with partial quantity adjustment

### Orders
- Session-based cart with quantity control
- Order creation with customer name / email
- Automatic stock adjustment on order or cancellation
- Admin order management (view, edit, delete)

### Reading & Ratings
- Track reading sessions (started / finished) per user per book
- 1–5 star rating per session
- Average rating displayed on every book detail page

### KPI Dashboards
- Revenue this month vs last month (Admin = 70 %, Supplier = 30 %)
- Order count, average order value
- Revenue trend sparkline (6 months)
- Best-selling books, top/least-rated books, genre popularity
- Inventory alerts (low-stock / out-of-stock)

### AI Recommendation Engine
A standalone **FastAPI microservice** (`ml-service/`) runs **SVD collaborative filtering** (Scipy) trained on reading-session ratings stored in MySQL.

| Endpoint | Description |
|---|---|
| `GET /recommend/{userId}?limit=8` | Personalised book recommendations |
| `POST /retrain` | Force model retrain after new ratings |
| `GET /status` | Model training status |

---

## Getting Started

### Prerequisites
- PHP ≥ 8.2 + Composer
- Node.js ≥ 18 (for asset compilation)
- MySQL 8 (or Docker)
- Python 3.11 + pip (for the ML service)

### 1 — Clone & install PHP dependencies
```bash
git clone https://github.com/YOUR_USERNAME/booknest.git
cd booknest
composer install
```

### 2 — Configure environment
```bash
cp .env .env.local
```
Edit `.env.local`:
```dotenv
DATABASE_URL="mysql://user:password@127.0.0.1:3306/booknest"
JWT_SECRET_KEY=%kernel.project_dir%/config/jwt/private.pem
JWT_PUBLIC_KEY=%kernel.project_dir%/config/jwt/public.pem
JWT_PASSPHRASE=your_passphrase
MAILER_DSN=null://null
ML_SERVICE_URL=http://127.0.0.1:8001
```

### 3 — Generate JWT keys
```bash
php bin/console lexik:jwt:generate-keypair
```

### 4 — Database
```bash
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate
```

### 5 — Assets
```bash
php bin/console asset-map:compile
```

### 6 — Create an admin user
```bash
php bin/console app:create-admin
```

### 7 — Start the Symfony dev server
```bash
symfony server:start
```
App is available at `http://127.0.0.1:8000`.

---

### ML Service (optional but recommended)

```bash
cd ml-service
pip install -r requirements.txt
```

Copy `.env` into `ml-service/` and set the same `DATABASE_URL`. Then:
```bash
uvicorn main:app --host 0.0.0.0 --port 8001 --reload
```

---

### Docker (alternative)
```bash
docker compose up -d
```
This starts MySQL + the Symfony app. Run migrations against the container:
```bash
docker compose exec php php bin/console doctrine:migrations:migrate
```

---

## Project Structure

```
src/
  Controller/    # AdminController, AuthController, ProductController, …
  Entity/        # Product, Category, Supplier, User, Commande, ReadingSession, …
  Repository/    # Doctrine repositories with KPI queries
  Service/       # ProductService, RecommendationService (HTTP client → ML)
  Form/          # Symfony form types
ml-service/      # FastAPI SVD recommendation microservice
templates/       # Twig templates (admin, supplier, product, cart, auth, …)
migrations/      # Doctrine database migrations
config/          # Symfony packages, security, routes
assets/          # JS (Stimulus) + CSS
```

---

## Security

- Passwords hashed with `bcrypt`
- JWT tokens for API routes
- CSRF tokens on all state-changing forms
- Role-based access control (`ROLE_ADMIN`, `ROLE_SUPPLIER`, `ROLE_CUSTOMER`)
- Session-based auth for web routes

---

## License

MIT
