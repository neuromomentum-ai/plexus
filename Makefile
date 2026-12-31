.PHONY: install test test-l12 test-php83 test-mariadb test-pgsql test-mysql lint lint-fix fork quality shell ui-install ui-build ui-test ui-check ui-e2e docs-shots demo

RUN = docker compose run --rm php

install:
	docker compose build
	$(RUN) composer install

test:
	$(RUN) vendor/bin/phpunit

# A copy of all the suite reads, under the container's /tmp, and the shell moved into it: vendor/ and composer.lock are
# not in it, so an install there leaves them as they are. $(1) names the copy.
copy = rm -rf /tmp/$(1) && mkdir /tmp/$(1) \
		&& cp -r composer.json phpunit.xml README.md .gitattributes SECURITY.md CHANGELOG.md CONTRIBUTING.md CODE_OF_CONDUCT.md ROADMAP.md LICENSE THIRD-PARTY-NOTICES.md Makefile docker-compose.yml .docker .github config database dist docs examples routes src tests workbench /tmp/$(1)/ && mkdir -p /tmp/$(1)/resources/dashboard && cp -r resources/views resources/models /tmp/$(1)/resources/ && cp -r resources/dashboard/src resources/dashboard/playwright.config.ts resources/dashboard/package.json resources/dashboard/package-lock.json /tmp/$(1)/resources/dashboard/ && cd /tmp/$(1)

# The suite against Laravel 12 (Testbench 10), in a copy under the container's /tmp: vendor/ and composer.lock stay as they are.
test-l12:
	$(RUN) bash -c 'set -e; $(call copy,l12) \
		&& composer require --dev --no-update "orchestra/testbench:^10.0" \
		&& composer update --no-interaction --prefer-dist --no-progress \
		&& vendor/bin/phpunit'

# The suite on PHP 8.3, the oldest PHP composer.json allows, in the php83 service and in a copy under its /tmp: vendor/,
# composer.lock and the PHP 8.4 image every other target runs stay as they are. It stops before installing, with a
# sentence, if the service's PHP is not 8.3, and installs the newest Composer picks for PHP 8.3: Laravel 13 today
# (Laravel 12 with PHP 8.3 runs in the CI alone).
test-php83:
	docker compose run --rm php83 bash -c 'set -e; $(call copy,php83) \
		&& { php -r "exit(PHP_VERSION_ID >= 80300 && PHP_VERSION_ID < 80400 ? 0 : 1);" || { echo "The php83 service is not PHP 8.3: rebuild it with docker compose build php83." >&2; exit 1; }; } \
		&& composer update --no-interaction --prefer-dist --no-progress \
		&& vendor/bin/phpunit'

# The suite against the mariadb service (MariaDB 11.4, what the first host runs), twice: with the `mariadb` driver and with
# the `mysql` driver, which a host's config/database.php may use for MariaDB. It fails if either fails. The service is
# started for this run and removed after it, whatever the result, so `make test` never needs it.
MARIADB_ENV = -e DB_HOST=mariadb -e DB_PORT=3306 -e DB_DATABASE=plexus_test -e DB_USERNAME=plexus -e DB_PASSWORD=plexus

test-mariadb:
	docker compose up -d --wait mariadb
	docker compose run --rm -e DB_CONNECTION=mariadb $(MARIADB_ENV) php vendor/bin/phpunit; \
		mariadb=$$?; \
		docker compose run --rm -e DB_CONNECTION=mysql $(MARIADB_ENV) php vendor/bin/phpunit; \
		mysql=$$?; \
		docker compose rm --stop --force mariadb; \
		echo "mariadb driver: exit $$mariadb; mysql driver: exit $$mysql"; \
		[ $$mariadb -eq 0 ] && [ $$mysql -eq 0 ]

# The suite against the postgres service (PostgreSQL 18). The service is started for this run and removed after it,
# whatever the result; the target fails if the suite failed.
PGSQL_ENV = -e DB_CONNECTION=pgsql -e DB_HOST=postgres -e DB_PORT=5432 -e DB_DATABASE=plexus_test -e DB_USERNAME=plexus -e DB_PASSWORD=plexus

test-pgsql:
	docker compose up -d --wait postgres
	docker compose run --rm $(PGSQL_ENV) php vendor/bin/phpunit; \
		pgsql=$$?; \
		docker compose rm --stop --force postgres; \
		echo "pgsql: exit $$pgsql"; \
		exit $$pgsql

# The suite against the mysql service (MySQL 8.4), with the `mysql` driver. The service is started for this run and
# removed after it, whatever the result; the target fails if the suite failed.
MYSQL_ENV = -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_PORT=3306 -e DB_DATABASE=plexus_test -e DB_USERNAME=plexus -e DB_PASSWORD=plexus

test-mysql:
	docker compose up -d --wait mysql
	docker compose run --rm $(MYSQL_ENV) php vendor/bin/phpunit; \
		mysql=$$?; \
		docker compose rm --stop --force mysql; \
		echo "mysql: exit $$mysql"; \
		exit $$mysql

lint:
	$(RUN) vendor/bin/pint --test $(FILES)

lint-fix:
	$(RUN) vendor/bin/pint

# Prints the commit where the branch left main, or nothing where there is none.
FORK = base=main; git rev-parse -q --verify refs/heads/main >/dev/null || base=origin/main; git merge-base HEAD $$base 2>/dev/null

fork:
	@$(FORK)

# A container for one check, without a terminal, so that its output goes whole into a log.
CHECK = docker compose run --rm -T
# Ends a check: shows its log and, where it failed, names it in .quality/red and marks the run red. $(1) names it.
verdict = code=$$?; cat .quality/log/$(1).txt; [ $$code -eq 0 ] || { red=1; echo $(1) >> .quality/red; }
# Writes what the fork point holds of a list, where it holds it, and names the copy for the script that reads it, so
# that a copy gone since is not read as none. $(1) names the list, $(2) the copy.
at_fork = if git cat-file -e "$$fork:$(1)" 2>/dev/null; then git show "$$fork:$(1)" > $(2); at_fork="$$at_fork $(2)"; fi

# PHP types, sizes with the dashboard's linter, copies, and texts written twice. Every check runs and writes to .quality/log/; one that fails
# is named in .quality/red, and the target fails. Where a container cannot start, no check runs and none is named. The
# lists that may only shrink are compared with those at the branch's fork point, where there is one.
quality:
	@red=; at_fork=; mkdir -p .quality/log; \
		rm -f .quality/php.json .quality/ui.json .quality/red .quality/sizes.fork.json .quality/baseline.fork.neon \
			.quality/repeats.fork.json .quality/log/*.txt; \
		$(CHECK) php true && $(CHECK) node true || { echo "make quality: a container did not start, so no check ran." >&2; exit 3; }; \
		fork=$$($(FORK)); \
		if [ -n "$$fork" ]; then \
			$(call at_fork,sizes.json,.quality/sizes.fork.json); \
			$(call at_fork,phpstan-baseline.neon,.quality/baseline.fork.neon); \
			$(call at_fork,repeats.json,.quality/repeats.fork.json); \
		fi; \
		$(CHECK) php vendor/bin/phpstan analyse --no-progress --memory-limit=1G > .quality/log/types.txt 2>&1; \
		$(call verdict,types); \
		$(CHECK) php vendor/bin/phpcs --standard=phpcs.xml --report=json --report-file=.quality/php.json src > .quality/log/sizes.txt 2>&1; \
		$(CHECK) node npx --no -- eslint src --format json --output-file ../../.quality/ui.json >> .quality/log/sizes.txt 2>&1; \
		$(CHECK) -e QUALITY_RAISE -e QUALITY_AT_FORK="$$at_fork" node node sizes.mjs >> .quality/log/sizes.txt 2>&1; \
		$(call verdict,sizes); \
		$(CHECK) node npx --no -- jscpd --config ../../.jscpd.json > .quality/log/copies.txt 2>&1; \
		$(call verdict,copies); \
		$(CHECK) -e QUALITY_RAISE -e QUALITY_AT_FORK="$$at_fork" node node repeats.mjs > .quality/log/repeats.txt 2>&1; \
		$(call verdict,repeats); \
		[ -z "$$red" ]

shell:
	$(RUN) bash

# The dashboard's interface (resources/dashboard). Its built files are committed in dist/; a host never needs Node.
NODE = docker compose run --rm node

ui-install:
	$(NODE) npm ci

ui-build:
	$(NODE) npm run build

ui-test:
	$(NODE) npm test

# Rebuild and fail if dist/ differs from what is committed: a changed, deleted or untracked file all count.
ui-check: ui-build
	git status --short -- dist
	test -z "$$(git status --porcelain -- dist)"

# The demos of the browser test: `demo` for the `dashboard` project and the fifteen that each have a demo of their own, one
# per project whose files write rows others read (docker-compose.yml; resources/dashboard/playwright.config.ts says which
# files).
BROWSER_DEMOS = demo demo-overruling demo-evaluating demo-documents demo-skills demo-writing demo-knowledge demo-knowledge-writing demo-triggers-writing demo-settings demo-journey demo-waiting demo-values demo-forms demo-subflow demo-agents

# The browser test (Playwright, in the browser service) against the sixteen demo services, which it reaches by name inside
# the Compose network (each demo installs the dashboard's files into itself as it starts). Always the seeded databases,
# whatever PLEXUS_DEMO_DB the caller's environment holds. All sixteen are started and waited for together; each has a
# database of its own, so the files that write run side by side. The demos are stopped and removed after the run,
# whatever the result, and the target fails if the test failed. A failed run keeps the demos' logs (each server's and
# queue worker's output) beside the traces, in one file, resources/dashboard/test-results/demo.log, where each line begins
# with the name of its demo.
ui-e2e:
	export PLEXUS_DEMO_DB=; docker compose up -d --wait $(BROWSER_DEMOS) \
		&& docker compose run --rm browser npx playwright test; \
		status=$$?; \
		if [ $$status -ne 0 ]; then \
			mkdir -p resources/dashboard/test-results; \
			docker compose logs --no-color $(BROWSER_DEMOS) > resources/dashboard/test-results/demo.log 2>&1; \
		fi; \
		docker compose rm --stop --force $(BROWSER_DEMOS); \
		exit $$status

# The pictures of the documentation (docs/images/), taken by e2e/docs-shots.spec.ts, which `make ui-e2e` never
# runs: from `demo`, and run-called.png from `demo-subflow`, the one demo with flows that call flows. Like ui-e2e it starts
# the demos, runs the two projects and removes the demos whatever the result.
docs-shots:
	export PLEXUS_DEMO_DB=; docker compose up -d --wait demo demo-subflow \
		&& docker compose run --rm -e DOCS_SHOTS=1 browser npx playwright test --project=docs-shots --project=docs-shots-subflow; \
		status=$$?; \
		docker compose rm --stop --force demo demo-subflow; \
		exit $$status

# The application to open in your own browser: http://localhost:8010/plexus, with rows to look at (seeded). With
# `make demo DB=/path/to/file.sqlite` it serves a copy of that SQLite file instead, as it is: the file is mounted
# read-only and never written, and nothing migrates or seeds the copy. Stop it with ctrl-c; the container is removed
# after it, so nothing of it stays behind.
demo:
	@test -z "$$DB" || test -f "$$DB" || { echo "DB=$$DB is not a file: give the path of a SQLite file." >&2; exit 1; }
	@test -z "$$DB" || test -r "$$DB" || { echo "DB=$$DB cannot be read: give a SQLite file you may read." >&2; exit 1; }
	if [ -n "$$DB" ]; then export PLEXUS_DEMO_DB="$$(realpath -- "$$DB")"; else export PLEXUS_DEMO_DB=; fi; docker compose up demo; docker compose rm --stop --force demo
