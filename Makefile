SHELL := bash

.DELETE_ON_ERROR:

.PHONY: all
all: lint test

# PHP source and test files, test bootstrap, and the util/ CLI scripts.
PHP_FILES := $(shell find src -type f -name '*.php' 2>/dev/null) $(wildcard init-test-environment.php) $(wildcard util/*)

.PHONY: lint
lint:
	@for f in $(PHP_FILES); do php -l "$$f" > /dev/null || exit 1; done
	@echo "lint ok: $(words $(PHP_FILES)) file(s)"

vendor/autoload.php: composer.json
	composer install

TEST_DIRS := $(shell ls -d src/*-test/php 2>/dev/null)

.PHONY: test
test: vendor/autoload.php
	php vendor/bin/phpsimplertest --bootstrap init-test-environment.php $(TEST_DIRS)

.PHONY: clean
clean:
	rm -rf out
