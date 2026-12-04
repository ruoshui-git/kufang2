TARGETS := build up test probes contract down lint static format audit
.DEFAULT_GOAL := up

.PHONY: $(TARGETS)
$(TARGETS):
	./run $@ $(if $(filter contract,$@),$(CONTRACT_ARGS))
