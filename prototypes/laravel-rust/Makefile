.DEFAULT_GOAL := up
.NOTPARALLEL:

TASKS := build up unit stack test lint format audit timings probes contract down
.PHONY: $(TASKS)

$(filter-out contract,$(TASKS)):
	./scripts/run.sh $@

# Additional runner arguments, such as report destinations.
contract:
	./scripts/run.sh contract $(REPORT_ARGS)
