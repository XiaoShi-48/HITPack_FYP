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

## Local Setup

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

Update `.env` with your own project values. 

## AI Assistance

Claude was used to assist with code development, debugging and documentation.

## Limitations

- Multi-turn and multi-category requests may lose or misinterpret earlier requirements.
- Material suitability depends on reliable product specifications; generated explanations require verification.
- External AI and search services can introduce latency, quota restrictions or failures.
- Chat processing may transmit customer messages and selected context to external providers.
- Payment-gateway integration, promotion codes and delivery tracking are outside the implemented scope.
- Forecasting is a demonstration using simulated history, not validated future-sales prediction.

## Usage and Permissions

Copyright © 2026 Yu Xiao Shi.

The original HITPack source code may be used, modified and shared for
personal, educational and other non-commercial purposes, provided that
credit is given to Yu Xiao Shi and a link to the original repository is retained.

Commercial use requires prior written permission from the author.
Contact: [yxs0804@gmail.com](mailto:yxs0804@gmail.com).

Third-party libraries remain subject to their respective licences.
