.PHONY: up test test-wire contract probes reconcile down versions check audit measure

up:
	./scripts/stack.sh up

test:
	./scripts/stack.sh test

test-wire:
	uv run --locked python -m unittest -v tests.test_wire

contract:
	./scripts/stack.sh contract $(CONTRACT_ARGS)

probes:
	./scripts/stack.sh probes

reconcile:
	./scripts/stack.sh reconcile

down:
	./scripts/stack.sh down

versions:
	./scripts/stack.sh versions

check:
	uv lock --check
	uv run --locked ruff check p3a_django scripts tests
	uv run --locked ruff format --check p3a_django scripts tests
	uv run --locked mypy p3a_django scripts tests

audit:
	./scripts/audit.sh

measure:
	./scripts/stack.sh measure
