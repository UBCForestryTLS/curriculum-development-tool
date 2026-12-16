# 🛠️ Project Setup Guidelines

## Requirements

- PHP `^8.2`
- Composer
- Laravel 11
- Node.js and npm
- PostgreSQL
- Python (for running the microservices under `python/services/`)

### Clone this repository

```
git clone https://github.com/forestryTLS/curriculum-development-tool.git
cd curriculum-development-tool
```

## Laravel Setup

### Install Dependencies

```
cd laravel
composer install
npm install
```

### Environment Setup

```
cp .env.example .env
```

Use `.env.example` as a template for `.env`, and modify values as required.

```
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=laravel
DB_USERNAME=root
DB_PASSWORD=
```

The instructions below assume these defaults. If you change any of them in `.env`, substitute your values into the commands accordingly.

### Application Key

```
php artisan key:generate
```

### Database Setup

#### Initialize a PostgreSQL cluster (one-time, only if not already done)

Check whether you already have a PostgreSQL cluster set up and running:

```
psql -U postgres -l
```

If you see a table of databases (`postgres`, `template0`, `template1`), the cluster is initialized and running. Skip ahead to **Create the `root` role**.

If you see `psql: could not connect to server`, the cluster either has not been created or is not running. Pick a directory to hold the cluster data (substitute your own path), then:

```
initdb -D <path-to-data-directory> --username=postgres
pg_ctl -D <path-to-data-directory> start
```

To stop the server later, use `pg_ctl -D <path-to-data-directory> stop`.

If you see `psql: command not found`, PostgreSQL is not installed; install it first.

#### Create the `root` role

Create the root role:

```
psql -U postgres -h 127.0.0.1 -c "CREATE ROLE root LOGIN PASSWORD '';"
```

The above command has a blank password. If setting a password, also set it in `.env`, under `DB_PASSWORD=`

#### Create the application database

```
psql -U postgres -h 127.0.0.1 -c "CREATE DATABASE laravel OWNER root;"
```


### Storage Setup

```
php artisan storage:link
```

### Optional: PHP upload limits (required for Course Material File uploads)

The Course Material File extraction feature lets users upload PDF course materials. PHP's default limits are small, so set these larger values in your active `php.ini`:

```ini
upload_max_filesize = 50M
post_max_size = 60M
memory_limit = 256M
```

Your active `php.ini` is the file listed as **"Loaded Configuration File"** when you run

```
php --ini
```

### Run migrations and seeders

```
php artisan migrate --seed
```

### Bloom reference (Progression Report)

After migrations, obtain `Blooms Taxonomy Verbs per Domain.xlsx` from a project maintainer and run from `laravel/`:

```bash
php artisan blooms:import "/path/to/Blooms Taxonomy Verbs per Domain.xlsx"
```

The vocabulary is not distributed with the repository. Keep the workbook and extracted data outside Git; `laravel/storage/app/imports/` is ignored and can be used for the file.

Only the supplied `.xlsx` layout is supported: sheet `VERBS`, headers in row **4**, data from row **5**:

| Column | Required header | Value |
| --- | --- | --- |
| B | `Domain` | Domain name |
| C | `N` | Positive integer level position |
| D | `Proto-verb` | Level name |
| E | `Verb` | Reference term |

Use values, not formulas, in B–E. Other columns/sheets are ignored. Blank rows are skipped, invalid rows are rejected, and duplicate assignments within a level are combined. All domains are imported; the report uses only Cognitive.

Matching terms are extracted from both the level (`Proto-verb`) and `Verb` columns.

Identical imports make no changes. To replace a different or partial reference, append `--replace` to the command. This replaces the entire Bloom reference with new record IDs; failed imports roll back, and curriculum data is untouched.

### Front-end Assets

The project uses Vite for SCSS compilation and JavaScript bundling. Two workflows are available:

**Development (with hot reload)**:

```
npm run dev
```

Vite starts a dev server on `http://localhost:5173/` and serves assets with hot module replacement.

**Production build**:

```
npm run build
```

Compiles a static bundle into `public/build/`. Use this for deployments or when you want to run the app without the dev server.

Both commands trigger a `prebuild`/`predev` hook that copies jQuery into `public/vendor/` (the same copy described in **Install Dependencies**). You do not need to run anything separately.

### Run the Application

Start the queue worker in one terminal:

``` 
php artisan queue:work
```

Note: If you need OCR, add this flag
``` 
php artisan queue:work --memory=2048
```

Run the application in another:

```
php artisan serve
```

Access the application at [http://localhost:8000](http://localhost:8000). If you want hot-reloading front-end assets while developing, also start the Vite dev server in a third terminal with `npm run dev`.

### AI mapping (Bedrock refactor)

The course mapping page now uses `python/services/lo_mapping_api`. Follow its [local setup instructions](./FastAPILOMappingService.md#mapping-api-bedrock-refactor) first, then set these in `laravel/.env` using the generated mapping API credentials:

```dotenv
LO_MAPPING_API_URL=http://127.0.0.1:8004
LO_MAPPING_API_KEY_ID=replace-with-generated-key-id
LO_MAPPING_API_KEY_SECRET=replace-with-generated-secret
```

For a deployed service, use its HTTPS API Gateway URL, including the stage path if needed. Keep these credentials server-side. `LO_MAPPING_SERVICE_URL` belongs to the legacy service and does not configure this API.

From `laravel/`, apply the mapping job/result migrations and reload configuration:

```bash
php artisan migrate
php artisan config:clear
```

Start the mapping worker in a separate terminal and leave it running:

```bash
php artisan queue:work mapping --queue=mapping
```

This uses the dedicated database queue even if `QUEUE_CONNECTION=sync`. Without this worker, submitted jobs stay pending. Restart it after changing code or configuration. Workers must share the database and cache used for job locks; the default file cache works for local workers sharing this checkout.

### Running Tests

The project uses a separate `.env.testing` file and a dedicated test database so that running tests do not interfere with the development data.

The committed `.env.testing.example` template is:

```
APP_NAME=Laravel
APP_ENV=testing
APP_KEY=
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=laravel_test
DB_USERNAME=root
DB_PASSWORD=
```

The instructions below assume these defaults.

**First-time setup**:

1. Create the test database:

   ```
   psql -U postgres -h 127.0.0.1 -c "CREATE DATABASE laravel_test OWNER root;"
   ```

2. Copy the test environment template:

   ```
   cp .env.testing.example .env.testing
   ```

3. Generate a separate app key for the testing environment:

   ```
   php artisan key:generate --env=testing
   ```

**Running the test suite**:

*Please note that this only runs the unit tests and feature tests. For the legacy SageMaker AI Suggestions tests, see [laravel/tests/Browser/AiSuggestionsE2E/README.md](../laravel/tests/Browser/AiSuggestionsE2E/README.md).*

```
composer test
```

*To run the program report browser tests, please check [laravel/tests/Browser/ProgramReports/README.md](../laravel/tests/Browser/ProgramReports/README.md) for setup and running instructions.*

For the new mapping workflow, run these from `laravel/` with dependencies installed and a migrated, seeded test database in `.env.testing`:

```bash
php scripts/check-test-db.php
php vendor/bin/pest tests/Feature/MappingJob*Test.php tests/Feature/ProcessMappingJobTest.php tests/Unit/MappingApiClientTest.php
npx playwright install chromium
npm run build
composer test:mapping-jobs-browser
```

Stop the Vite dev server before the browser tests so they use the built assets. These tests simulate processing and use the real Laravel routes. No mapping API, queue worker or AWS access is needed. Test data is rolled back after each test.

## Python Setup

From the project root, run `cd python` to enter the `python` directory.
If you are currently in the `laravel` directory, first run `cd ..` and then `cd python`.

### Navigate to a service
From the project `python` directory:

``` 
cd services/<service_name>
```

### Activate virtual environment

#### Unix

``` 
python3 -m venv env
source env/bin/activate
```

#### Windows

``` 
python -m venv env
.\env\Scripts\activate
```

### Install Dependencies

``` 
pip install -r requirements.txt
```
Also check the service's documentation under `docs/` for additional specific setup steps.

### Run the Service

For `lo_mapping_api`, use the [Uvicorn command in its setup guide](./FastAPILOMappingService.md#mapping-api-bedrock-refactor). For the other services:

``` 
python3 -m app.main 
```
