APP_NAME := externalstoragepcloud
ARTIFACTS_DIR := build/artifacts
PACKAGE_DIR := $(ARTIFACTS_DIR)/$(APP_NAME)
PACKAGE_FILE := $(ARTIFACTS_DIR)/$(APP_NAME).tar.gz

.PHONY: appstore clean

appstore:
	rm -rf "$(PACKAGE_DIR)" "$(PACKAGE_FILE)"
	mkdir -p "$(PACKAGE_DIR)"
	rsync -a --exclude-from=.nextcloudignore ./ "$(PACKAGE_DIR)/"
	tar -czf "$(PACKAGE_FILE)" -C "$(ARTIFACTS_DIR)" "$(APP_NAME)"

clean:
	rm -rf "$(ARTIFACTS_DIR)"
