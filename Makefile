MAKEFLAGS += --no-print-directory
.DEFAULT_GOAL := help

CORE_TARGETS := core-test-ci-unit core-test-integration-shards core-test-up core-test-env core-test-reset core-test-install core-test-unit core-test-fast core-test-file core-test-shard core-test-tia core-test-release core-test-release-sample core-test-execution core-test-observability core-test-network core-test-platforms core-test-acquisition core-test-documents core-test-ai core-test-concurrency core-test-e2e core-test-faults core-test-load core-quality core-test-regression core-test-report core-test-down
.PHONY: $(CORE_TARGETS)
$(CORE_TARGETS):
	@python3 docker/tests/process-core/rig.py $@

ifneq ($(CORE_TEST_PREBUILT),1)
core-test-up: ci-kit-build
endif

.PHONY: ci-kit-build
ci-kit-build:
	cd tools/estimates-kit && cargo build --release --locked

.PHONY: help FORCE
help:
	@$(MAKE) -f docker/Makefile help

%: FORCE
	@$(MAKE) -f docker/Makefile $@

FORCE:

.PHONY: core-manifest-check ci-contract ci-phpstan ci-kit-contract ci-fast ci-rust
core-manifest-check:
	php tests/Support/ProcessCore/refresh-baseline.php --check
	php tests/Support/ProcessCore/verify-baseline.php
	python3 -B docker/tests/process-core/fixture_manifest.py .
	PYTHONPATH=docker/tests/process-core python3 -B -c 'import rig; rig.verify_dependencies()'

ci-contract:
	bash docker/tests/ci-contract.sh

ci-phpstan:
	PYTHONPATH=docker/tests/process-core python3 -B -c 'import rig; rig.verify_static_analysis_policy()'
	vendor/bin/phpstan analyse --memory-limit=2G --no-progress
	vendor/bin/phpstan analyse -c phpstan-strict-offsets.neon --memory-limit=2G --no-progress $$(PYTHONPATH=docker/tests/process-core python3 -B -c 'import rig; print(*rig.STRICT_OFFSETS_DIRS)')

ci-kit-contract:
	test -x tools/estimates-kit/target/release/agelto-estimates-kit
	AGELTO_DOC_KIT_BINARY="$(CURDIR)/tools/estimates-kit/target/release/agelto-estimates-kit" vendor/bin/pest --no-tia --compact --fail-on-empty-test-suite --fail-on-skipped --log-junit=storage/app/junit-kit.xml tests/Unit/Procurement/Extraction/Verification/EstimateCompletenessTest.php tests/Unit/Procurement/Extraction/Verification/PublicationCompletenessTest.php

ci-rust:
	cd tools/estimates-kit && cargo fmt --check && cargo clippy --locked --all-targets -- -D warnings && cargo test --locked && cargo build --release --locked
	cd tools/agelto-supervisor && cargo fmt --check && cargo clippy --locked --all-targets -- -D warnings && cargo test --locked

ci-fast: ci-contract core-manifest-check
	php scripts/check-domain-boundaries.php
	vendor/bin/pint --test
	python3 -B -m unittest discover -s docker/tests/process-core -p 'test_*.py'
	$(MAKE) ci-phpstan
