# HITPack

**An AI-assisted e-commerce platform for biodegradable packaging sales and customer advisory.**

HITPack combines a packaging storefront, a conversational shopping assistant and an administration dashboard. Customers can explore products, clarify packaging requirements, calculate carton quantities and request cart updates through chat. The assistant combines coded rules with language-model assistance, while application code controls calculations and purchase validation.

Developed as a Final Year Project for the Bachelor of Software Engineering (Honours), Universiti Tunku Abdul Rahman.

## Features

### Customer storefront

- Browse product categories and individual product details.
- Register, log in, manage account information and reset passwords.
- Manage cart quantities, place orders and view order history.
- Purchase packaging by the carton, with pieces-per-carton information.

### Conversational assistant

| Capability | Examples |
| --- | --- |
| Routine enquiries | Product-code availability checks and predefined answers |
| Search and guidance | Semantic product search, material explanations and business-scenario guidance |
| Clarification and calculations | Extract requirements, ask follow-up questions and calculate cartons |
| Conversation context | Interpret short follow-ups and compare previously displayed products |
| Cart actions | Resolve products and quantities, request login and validate stock |
| Connected workflows | Continue from discovery and recommendation to supported cart actions |

The assistant supports English, Malay and Chinese. Knowledge requests can use cached answers or Tavily web search. Product cards and contextual quick replies help customers continue the conversation.

### Administration

- Product management, including images stored in Supabase Storage.
- Order management with validated status transitions.
- Sales summaries and category charts.
- Configurable low-stock alert threshold.
- Demonstration sales forecasting using simulated historical data and current-month sales; this is not a trained predictive model.

## Technology

Versions below reflect the current repository manifests.

| Component | Technology |
| --- | --- |
| Backend | PHP 8.3+, Laravel 13 |
| Interface | Blade, Livewire, Tailwind CSS 4, Vite 8 |
| Database | PostgreSQL with pgvector, hosted through Supabase |
| Product images | Supabase Storage via its S3-compatible API |
| AI services | OpenRouter for chat generation, intent extraction and embeddings |
| Web search | Tavily |
| Charts | Larapex Charts |
| Tests | PHPUnit 12 |
| Deployment | Docker, Nginx and PHP-FPM; Render configuration included |

## How the assistant works

1. `ChatController` validates conversation access and obtains request signals from `IntentClassifier`.
2. Supported actions can be handled by dedicated responders, including quick replies, purchases, availability checks and carton calculations.
3. Requests requiring further processing continue through `OpenRouterService`, which coordinates domain checks, routine responses, scenario guidance, knowledge retrieval and recommendations.
4. `IntentExtractor` uses an LLM when needed to turn customer requirements into structured filters. Product retrieval and application-based filtering select candidates.
5. Reply generation is used where needed. The response can include product cards, quick replies and cart-action metadata.

These are conditional routes, not a mandatory sequence for every message. `DomainGuard` screens recognised off-topic patterns, while system instructions guide model behaviour. Neither provides a guarantee against every unsuitable response.

`CartService` centralises cart validation. Adding a product to the cart does not reserve inventory or place an order. Checkout checks stock within a database transaction and creates an order with an initial pending status.

## Local setup

### Requirements

- PHP 8.3 or later with the extensions required by Composer, including PostgreSQL support (`pdo_pgsql`).
- Composer 2.
- Node.js 20.19+ or 22.12+ and npm, compatible with the locked Vite dependencies.
- A Supabase project with PostgreSQL, pgvector and a product-image bucket.
- OpenRouter and Tavily credentials for the corresponding AI features.

The application migrations use PostgreSQL vectors and SQL functions. The SQLite default in `.env.example` is not sufficient for a full application installation.

### 1. Install dependencies

From the project root:

```bash
composer install
npm ci
```

Copy `.env.example` to `.env`, then generate an application key:

```bash
php artisan key:generate
```

### 2. Configure the environment

Update `.env` with your own project values. The supplied `.env.example` is a Laravel template and does not include every HITPack integration setting.

```dotenv
APP_NAME=HITPack
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

DB_CONNECTION=pgsql
DB_HOST=<database-host>
DB_PORT=<database-port>
DB_DATABASE=postgres
DB_USERNAME=<database-user>
DB_PASSWORD=<database-password>

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=sync

SUPABASE_URL=https://<project-ref>.supabase.co
SUPABASE_ANON_KEY=<anon-key>
SUPABASE_SERVICE_KEY=<server-service-key>
SUPABASE_STORAGE_BUCKET=products
FILESYSTEM_DISK=supabase
SUPABASE_S3_KEY=<s3-access-key>
SUPABASE_S3_SECRET=<s3-secret>
SUPABASE_S3_REGION=<project-region>
SUPABASE_S3_ENDPOINT=<s3-endpoint>

OPENROUTER_API_KEY=<api-key>
OPENROUTER_BASE_URL=https://openrouter.ai/api/v1
OPENROUTER_CHAT_MODEL=<available-chat-model>
OPENROUTER_FALLBACK_MODELS=<comma-separated-model-ids>
OPENROUTER_INTENT_FALLBACK_MODEL=<available-intent-model>
OPENROUTER_EMBEDDING_MODEL=openai/text-embedding-3-small
OPENROUTER_PAID_FALLBACK_MODEL=
OPENROUTER_PAID_FALLBACK_MIN_CREDIT=2.5

TAVILY_API_KEY=<api-key>
MAIL_MAILER=log
```

Use the connection settings supplied by your Supabase project. Keep credentials in environment variables; never commit `.env`. Configure SMTP to deliver password-reset emails; the local `log` mailer only writes messages to the application log.

Model IDs in `config/openrouter.php` are configuration defaults, not guarantees of ongoing provider availability. A paid fallback is optional and is subject to a credit check. Embedding calls have their own provider pricing even if chat uses free models.

### 3. Prepare the database and storage

Enable the `vector` extension in the target database before running migrations:

```sql
CREATE EXTENSION IF NOT EXISTS vector;
```

Then run:

```bash
php artisan migrate
```

Additional Supabase setup is required:

- Configure the `products` storage bucket and public read access needed for product images.
- Configure database grants and row-level security for the application's intended REST access. Keep service credentials server-side.
- Provision the `search_products` RPC used by `SupabaseService::semanticSearch`. It accepts `query_embedding`, `match_limit` and `match_offset` and must return the product fields consumed by the recommender. Its definition is not included in the repository migrations, so obtain the existing deployment definition or implement and verify it before using semantic product search.
- `search_knowledge_cache` is defined by the migrations. The optional `get_distinct_categories` RPC has a table-query fallback in the service.

Use the same Supabase database for Laravel's database connection and the REST endpoints.

### 4. Prepare catalogue data

Review the seeders before using them. They contain project-specific configuration: `AdminUserSeeder` provisions a predefined account, `ProductSeeder` refers to an existing Supabase image project, and `SalesSeeder` assumes particular record IDs. Adapt them for your own development database before running them; do not blindly seed an existing deployment.

After preparing an administrator account, use `/admin/login` to manage products. Customer registration is available at `/register`.

Generate missing product embeddings after loading the catalogue:

```bash
php artisan products:embed
```

To regenerate all product embeddings:

```bash
php artisan products:embed --force
```

The schema and product observer expect 1,536-dimensional embeddings. Changing embedding models requires compatible schema changes where necessary, regeneration of stored embeddings and retrieval testing. Product and query vectors must use the same model. Product creation and changes to name, category or description also trigger embedding generation; failures are logged.

### 5. Run locally

Run these commands in separate terminals:

```bash
php artisan serve
```

```bash
npm run dev
```

Open `http://localhost:8000`. To create compiled frontend assets, run `npm run build`.

## Testing

```bash
composer test
```

The PHPUnit configuration uses an in-memory SQLite database. Focused tests cover routine responses, carton parsing, guest login/cart confirmation and checkout behaviour. The normal application migrations remain PostgreSQL-specific; SQLite tests are not a substitute for integration checks against Supabase.

The FYP evaluation separately recorded 44 passes out of 45 manual system test cases (97.8%), including five passing response-time tests, four of five recommendation scenarios and seven security/robustness cases. Five participants produced a mean SUS score of 89/100 and UAT item averages of 4.40–5.00/5. These are historical evaluation results, not the automated suite's current result or a guarantee for every request.

## Deployment

`Dockerfile`, `docker/` and `render.yaml` provide the Render deployment configuration. Supply database, storage, AI and mail settings through the hosting environment, set `APP_DEBUG=false`, and preserve a stable `APP_KEY`. The health-check path is `/up`.

The container entrypoint runs migrations and **runs `AdminUserSeeder` on every startup**, resetting the configured administrator account. Review and adapt that behaviour before deploying with your own accounts. Product-search RPCs, storage policies and catalogue data still require the setup described above.

## Project structure

```text
app/Http/Controllers/       Storefront, chat, checkout and admin controllers
app/Services/Chat/          Intent handling, responders, filtering and prompts
app/Services/              AI, embedding, Supabase and cart services
app/Observers/             Product embedding update hooks
app/Console/Commands/      Catalogue embedding command
config/                    Integration and application configuration
resources/views/           Storefront, dashboard and chat interface
routes/web.php             Application routes
database/migrations/      Database schema and knowledge-search functions
database/seeders/         Project-specific seed data
tests/                    Unit and feature tests
docker/                   Web server and container startup configuration
```

## Limitations

- Multi-turn and multi-category requests may lose or misinterpret earlier requirements.
- Material suitability depends on reliable product specifications; generated explanations require verification.
- External AI and search services can introduce latency, quota restrictions or failures.
- Chat processing may transmit customer messages and selected context to external providers.
- Payment-gateway integration, promotion codes and delivery tracking are outside the implemented scope.
- Forecasting is a demonstration using simulated history, not validated future-sales prediction.

## Author

Yu Xiao Shi — Final Year Project, Universiti Tunku Abdul Rahman.
