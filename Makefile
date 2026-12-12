# =============================================================================
# Nidlo Backend - Makefile
# =============================================================================
# Self-contained build/deploy/test interface for the Laravel backend.
# Works standalone - no dependency on the root monorepo Makefile.
#
# Usage:
#   make setup        - First-time local setup
#   make dev          - Start all dev services (serve + queue + reverb)
#   make test         - Run all tests
#   make deploy       - Deploy update to server (pull + migrate + restart)
#   make deploy-setup - First-time server provisioning
#   make help         - Show all commands
# =============================================================================

.DEFAULT_GOAL := help
SHELL := /bin/bash

# Paths
DEPLOY_DIR   := ./deploy
PHP_VERSION  := 8.4

# Env-derived bits. Read from .env so deploy commands target the right
# supervisor program / queue / etc. per environment.
APP_ENV      ?= $(shell grep -E '^APP_ENV=' .env 2>/dev/null | cut -d= -f2 | tr -d '"' | head -1)

# Server layout (matches deploy/supervisor/, deploy/nginx/, deploy/cron/):
#   /var/www/nidlo/warp-production   (APP_ENV=production)
#   /var/www/nidlo/warp-staging      (APP_ENV=staging)
# Both checkouts owned by the `deploy` user (NOT www-data).
APP_DIR      := /var/www/nidlo/warp-$(APP_ENV)
APP_USER     := deploy
# Pre-migration database dumps live outside the checkout so `git reset --hard`
# and the web server never touch them. Retention is managed on the server.
BACKUP_DIR   ?= $(HOME)/backups/warp-$(APP_ENV)

# =============================================================================
# SETUP - First-Time Local Installation
# =============================================================================

.PHONY: setup setup-fresh install env

setup: install env migrate seed ## Full local setup (install + migrate + seed)
	@echo ""
	@echo "  Backend setup complete!"
	@echo "  Run 'make dev' to start development services."
	@echo ""

setup-fresh: install env ## Fresh setup - drops all tables + re-migrates (DEV ONLY - NEVER on prod/staging; logs every user out)
	php artisan migrate:fresh --seed
	php artisan migrate:fresh --seed --env=testing
	@echo "Fresh setup complete"

install: ## Install PHP dependencies
	composer install --no-interaction --prefer-dist

env: ## Create .env from example if missing
	@if [ ! -f .env ]; then \
		cp .env.example .env; \
		php artisan key:generate; \
		echo ".env created - update credentials"; \
	else \
		echo ".env already exists"; \
	fi
	@if [ ! -f .env.testing ]; then \
		cp .env.example .env.testing; \
		echo ".env.testing created - update credentials"; \
	fi

# =============================================================================
# LOCAL DEVELOPMENT
# =============================================================================

.PHONY: dev serve queue websocket stop

dev: ## Start all dev services (serve + queue + reverb in background)
	@echo "Starting backend dev services..."
	@mkdir -p .pids .logs
	@# Queue worker
	@if [ -f .pids/queue.pid ] && kill -0 $$(cat .pids/queue.pid) 2>/dev/null; then \
		echo "  Queue worker already running (PID $$(cat .pids/queue.pid))"; \
	else \
		php artisan queue:listen redis --tries=3 --timeout=90 >> .logs/queue.log 2>&1 & echo $$! > .pids/queue.pid; \
		echo "  Queue worker started (PID $$(cat .pids/queue.pid))"; \
	fi
	@# Reverb WebSocket
	@if [ -f .pids/reverb.pid ] && kill -0 $$(cat .pids/reverb.pid) 2>/dev/null; then \
		echo "  Reverb already running (PID $$(cat .pids/reverb.pid))"; \
	else \
		php artisan reverb:start --port=8080 >> .logs/reverb.log 2>&1 & echo $$! > .pids/reverb.pid; \
		echo "  Reverb started (PID $$(cat .pids/reverb.pid))"; \
	fi
	@echo ""
	@echo "  API served by Valet at https://backend.nidlo.test"
	@echo "  Queue worker + Reverb running in background"
	@echo "  Logs: tail -f .logs/*.log"
	@echo "  Stop: make stop"

serve: ## Start PHP dev server (foreground, port 8000)
	php artisan serve --port=8000

queue: ## Run queue worker (foreground)
	php artisan queue:listen redis --tries=3 --timeout=90

websocket: ## Run Reverb WebSocket server (foreground, port 8080)
	php artisan reverb:start --port=8080

stop: ## Stop background dev services (queue + reverb)
	@if [ -f .pids/queue.pid ]; then \
		kill $$(cat .pids/queue.pid) 2>/dev/null && echo "Queue worker stopped" || echo "Queue worker not running"; \
		rm -f .pids/queue.pid; \
	fi
	@if [ -f .pids/reverb.pid ]; then \
		kill $$(cat .pids/reverb.pid) 2>/dev/null && echo "Reverb stopped" || echo "Reverb not running"; \
		rm -f .pids/reverb.pid; \
	fi

# =============================================================================
# TESTING
# =============================================================================

.PHONY: test test-pest test-unit test-feature lint pint phpstan format

test: ## Run all tests (Pest, --env=testing)
	php artisan test --env=testing

test-pest: ## Run tests via Pest directly
	./vendor/bin/pest --env=testing

test-unit: ## Run unit tests only
	php artisan test --env=testing --testsuite=Unit

test-feature: ## Run feature tests only
	php artisan test --env=testing --testsuite=Feature

lint: pint phpstan ## Run all linters (Pint + Larastan)

pint: ## Run Laravel Pint (code formatting)
	./vendor/bin/pint

phpstan: ## Run Larastan (static analysis)
	./vendor/bin/phpstan analyse

format: pint ## Format code (alias for pint)

# =============================================================================
# DATABASE
# =============================================================================

.PHONY: migrate migrate-fresh migrate-test migrate-make seed db-reset

migrate: ## Run database migrations
	php artisan migrate

migrate-fresh: ## Fresh migration - drops all tables (DEV ONLY - NEVER on prod/staging; logs every user out)
	php artisan migrate:fresh --seed

migrate-test: ## Run testing database migrations
	php artisan migrate --env=testing

migrate-make: ## Create a new migration (usage: make migrate-make NAME=create_orders_table)
	php artisan make:migration $(NAME)

seed: ## Run database seeders
	php artisan db:seed

db-reset: ## Reset dev + test databases (DEV ONLY - NEVER on prod/staging; logs every user out)
	php artisan migrate:fresh --seed
	php artisan migrate:fresh --seed --env=testing
	@echo "Both databases reset"

# =============================================================================
# CACHE & OPTIMIZE
# =============================================================================

.PHONY: cache-clear cache optimize

cache-clear: ## Clear all caches (config, route, view, GraphQL)
	php artisan config:clear
	php artisan route:clear
	php artisan view:clear
	php artisan lighthouse:clear-cache 2>/dev/null || true
	php artisan cache:clear
	@echo "All caches cleared"

cache: ## Cache config, routes, views for production
	php artisan config:cache
	php artisan route:cache
	php artisan view:cache
	@echo "All caches built"

optimize: cache ## Optimize for production (cache all)
	php artisan event:cache 2>/dev/null || true
	@echo "Backend optimized"

# =============================================================================
# SERVER DEPLOYMENT - Self-contained (no root monorepo needed)
# =============================================================================

.PHONY: deploy recache db-backup deploy-setup deploy-staging deploy-production server-status server-logs

deploy: ## Deploy code update to server (maintenance mode + migrate + cache rebuild + FPM reload + health gate + reverb restart)
	@if [ -z "$(APP_ENV)" ]; then echo "APP_ENV not set (no .env?)"; exit 1; fi
	@echo "\n  Deploying $(APP_ENV)...\n"
	# 1. Maintenance mode FIRST. Live traffic sees a clean 503 page rather
	#    than the 500s that fly while caches are mid-rebuild + opcache is
	#    stale. `--retry=15` tells clients to retry after 15s.
	php artisan down --retry=15 --render="errors::503" || true
	# 2. Pull the same branch this checkout is on (staging or production).
	#    `reset --hard` matches origin exactly - same idempotent pattern fitscan uses.
	# Remember the running commit so a failed health gate can say how to roll back.
	git rev-parse HEAD > storage/app/deploy-previous-sha
	git fetch origin
	git reset --hard origin/$$(git rev-parse --abbrev-ref HEAD)
	composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev
	# `composer install` is a NO-OP when dependencies are unchanged, so
	# `--optimize-autoloader` above never fires on a code-only push. After
	# any `git mv` / file rename the classmap then goes stale and
	# `route:cache` below fails to resolve the moved class. Force a fresh
	# authoritative classmap every deploy - this is the single line that
	# prevents the wedged-routes-cache incident from recurring.
	composer dump-autoload --optimize --classmap-authoritative --no-interaction
	# 3. Migrate, then rebuild caches from the freshly-pulled code + .env.
	#    The cache steps are EXPLICIT + chained with `&&` (not the opaque
	#    `php artisan optimize`) so a failing step - e.g. route:cache
	#    hitting a bad route file - aborts the deploy RIGHT HERE with the
	#    real error, while maintenance mode is still on, instead of
	#    silently leaving a half-cached wedged app for the health gate to
	#    catch with a generic "investigate the log".
	#    A dump taken right before migrating is the only way back from a bad migration.
	$(MAKE) db-backup
	php artisan migrate --force
	php artisan optimize:clear
	php artisan config:cache \
		&& php artisan route:cache \
		&& php artisan view:cache \
		&& php artisan event:cache
	php artisan lighthouse:clear-cache 2>/dev/null || true
	# 4. Reload PHP-FPM so its opcache + workers pick up the new bytecode.
	#    Without this, workers serve old code until they naturally recycle.
	sudo systemctl reload php$(PHP_VERSION)-fpm
	# 5. HEALTH GATE - if the app doesn't 200 on /up, leave maintenance
	#    mode ON so operators see the failure (and users see the 503 page)
	#    instead of letting a broken deploy go live.
	# curl targets 127.0.0.1 with the real Host header so nginx routes the
	# request to the matching server block (without it the default block
	# returns a connection close and gives a false negative every time).
	# sleep 2 gives php-fpm reload a moment to finish before we probe.
	@sleep 2; \
	HOST=$$(grep -m1 '^APP_URL=' .env | cut -d= -f2- | tr -d "'" | tr -d '"' | sed 's|https*://||' | cut -d/ -f1); \
	if ! curl -sf -o /dev/null -H "Host: $$HOST" http://127.0.0.1/up \
		|| ! curl -sf -o /dev/null -H "Host: $$HOST" http://127.0.0.1/admin/health; then \
		echo "\n  Health check FAILED (app or database). Staying in maintenance mode."; \
		echo "  Investigate: tail storage/logs/laravel.log"; \
		echo "  Once fixed:  sudo -u $(APP_USER) php artisan up"; \
		echo "  Previous commit: $$(cat storage/app/deploy-previous-sha)"; \
		echo "  Pre-migration dump: $$(ls -1t $(BACKUP_DIR)/*.dump 2>/dev/null | head -1)"; \
		exit 1; \
	fi
	# 6. Queue + Reverb. queue:restart is a signal flag in Redis - workers
	#    exit cleanly on their next loop and supervisor's autorestart brings
	#    them back running the new code. Reverb needs an explicit restart
	#    because its long-lived WS process doesn't poll for signal flags.
	php artisan queue:restart
	sudo supervisorctl restart nidlo-reverb-$(APP_ENV)
	# 7. Maintenance mode OFF, traffic resumes against verified code.
	php artisan up
	@echo "\n  $(APP_ENV) deploy complete!\n  Verify: sudo supervisorctl status\n"

db-backup: ## Dump the app database (pg_dump custom format) into BACKUP_DIR
	@mkdir -p $(BACKUP_DIR) && chmod 700 $(BACKUP_DIR)
	@set -euo pipefail; \
	env_val() { grep -m1 "^$$1=" .env | cut -d= -f2- | tr -d "'" | tr -d '"'; }; \
	file="$(BACKUP_DIR)/$(APP_ENV)-$$(date +%Y%m%d-%H%M%S)-$$(git rev-parse --short HEAD).dump"; \
	PGPASSWORD="$$(env_val DB_PASSWORD)" pg_dump --format=custom --no-owner \
		--host="$$(env_val DB_HOST)" --port="$$(env_val DB_PORT)" \
		--username="$$(env_val DB_USERNAME)" --dbname="$$(env_val DB_DATABASE)" \
		--file="$$file"; \
	chmod 600 "$$file"; \
	echo "  Database dumped to $$file"

recache: ## Re-read .env into the runtime config cache safely (run after editing .env on the server)
	@if [ -z "$(APP_ENV)" ]; then echo "APP_ENV not set (no .env?)"; exit 1; fi
	@echo "\n  Rebuilding $(APP_ENV) caches under maintenance mode...\n"
	php artisan down --retry=15 --render="errors::503" || true
	php artisan optimize:clear
	# Explicit + chained (not opaque `php artisan optimize`) so a failing
	# cache step aborts here with the real error instead of leaving a
	# wedged half-state for the health gate to report generically.
	php artisan config:cache \
		&& php artisan route:cache \
		&& php artisan view:cache \
		&& php artisan event:cache
	sudo systemctl reload php$(PHP_VERSION)-fpm
	@sleep 2; \
	HOST=$$(grep -m1 '^APP_URL=' .env | cut -d= -f2- | tr -d "'" | tr -d '"' | sed 's|https*://||' | cut -d/ -f1); \
	if ! curl -sf -o /dev/null -H "Host: $$HOST" http://127.0.0.1/up; then \
		echo "\n  Health check FAILED. Staying in maintenance mode."; \
		echo "  Once fixed:  sudo -u $(APP_USER) php artisan up"; \
		exit 1; \
	fi
	php artisan up
	@echo "  $(APP_ENV) caches rebuilt; PHP-FPM reloaded; up."

deploy-setup: ## First-time server provisioning (interactive - picks staging or production)
	@bash $(DEPLOY_DIR)/setup-server.sh

deploy-staging: ## First-time staging server setup
	@bash $(DEPLOY_DIR)/setup-server.sh --staging

deploy-production: ## First-time production server setup
	@bash $(DEPLOY_DIR)/setup-server.sh --production

deploy-configs: ## Install/update Nginx + Supervisor + Cron configs for THIS env on server
	@if [ -z "$(APP_ENV)" ]; then echo "APP_ENV not set (no .env?)"; exit 1; fi
	@echo "Installing server configs for $(APP_ENV)..."
	sudo cp $(DEPLOY_DIR)/nginx/nidlo-warp-$(APP_ENV).conf /etc/nginx/sites-available/nidlo-warp-$(APP_ENV)
	sudo ln -sf /etc/nginx/sites-available/nidlo-warp-$(APP_ENV) /etc/nginx/sites-enabled/nidlo-warp-$(APP_ENV)
	sudo cp $(DEPLOY_DIR)/supervisor/nidlo-queue-$(APP_ENV).conf /etc/supervisor/conf.d/
	sudo cp $(DEPLOY_DIR)/supervisor/nidlo-reverb-$(APP_ENV).conf /etc/supervisor/conf.d/
	sudo supervisorctl reread
	sudo supervisorctl update
	@echo ""
	@echo "Configs installed for $(APP_ENV). Next:"
	@echo "  1. sudo nginx -t && sudo systemctl reload nginx"
	@echo "  2. Install scheduler cron:  sudo crontab -u $(APP_USER) -e"
	@echo "     Paste line from:         $(DEPLOY_DIR)/cron/nidlo-scheduler-$(APP_ENV)"

server-status: ## Check server services status
	@echo "=== Supervisor ==="
	@sudo supervisorctl status 2>/dev/null || echo "Supervisor not available"
	@echo ""
	@echo "=== Systemd Services ==="
	@sudo systemctl is-active --quiet nginx && echo "Nginx: active" || echo "Nginx: inactive"
	@sudo systemctl is-active --quiet php$(PHP_VERSION)-fpm && echo "PHP-FPM: active" || echo "PHP-FPM: inactive"
	@sudo systemctl is-active --quiet postgresql && echo "PostgreSQL: active" || echo "PostgreSQL: inactive"
	@sudo systemctl is-active --quiet redis-server && echo "Redis: active" || echo "Redis: inactive"
	@echo ""
	@echo "=== Cron ==="
	@sudo crontab -u $(APP_USER) -l 2>/dev/null | grep -c "schedule:run" | xargs -I{} echo "Scheduler cron entries: {}"

server-logs: ## Tail server logs (supervisor + nginx) for THIS env
	@if [ -z "$(APP_ENV)" ]; then echo "APP_ENV not set (no .env?)"; exit 1; fi
	@echo "Tailing $(APP_ENV) logs (Ctrl+C to stop)..."
	@sudo tail -f /var/log/supervisor/nidlo-*-$(APP_ENV).log \
	              /var/log/nginx/warp-$(APP_ENV)_*.log

# =============================================================================
# UTILITIES
# =============================================================================

.PHONY: tinker routes clear key storage-link

tinker: ## Open Laravel Tinker REPL
	php artisan tinker

routes: ## List all registered routes
	php artisan route:list

clear: cache-clear ## Alias for cache-clear

key: ## Generate application key
	php artisan key:generate

storage-link: ## Create storage symlink
	php artisan storage:link

# =============================================================================
# HELP
# =============================================================================

.PHONY: help

help: ## Show this help message
	@echo ""
	@echo "  Nidlo Backend - Commands"
	@echo "  ════════════════════════════════════════════════════════════"
	@echo ""
	@awk 'BEGIN {FS = ":.*?## "} /^[a-zA-Z_-]+:.*?## / {printf "  \033[36m%-20s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)
	@echo ""
	@echo "  Environments:"
	@echo "    Local   → make dev (Valet serves API, queue + reverb in background)"
	@echo "    Server  → make deploy (pull + migrate + restart workers)"
	@echo "    CI/CD   → .github/workflows/ (auto test + deploy)"
	@echo ""
