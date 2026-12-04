.DEFAULT_GOAL := up
.NOTPARALLEL:

TASKS := build up unit stack test check lint format audit timings probes contract reset down
.PHONY: $(TASKS)

$(filter-out contract,$(TASKS)):
	./scripts/run.sh $@

# Additional runner arguments, such as report destinations.
contract:
	./scripts/run.sh contract $(REPORT_ARGS)
