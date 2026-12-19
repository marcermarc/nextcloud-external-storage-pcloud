APP_NAME := externalstoragepcloud
ARTIFACTS_DIR := build/artifacts
PACKAGE_DIR := $(ARTIFACTS_DIR)/$(APP_NAME)
PACKAGE_FILE := $(ARTIFACTS_DIR)/$(APP_NAME).tar.gz

.PHONY: appstore clean

appstore:
	rm -rf "$(PACKAGE_DIR)" "$(PACKAGE_FILE)"
	mkdir -p "$(PACKAGE_DIR)"
	rsync -a --chmod=D755,F644 --exclude-from=.nextcloudignore ./ "$(PACKAGE_DIR)/"
	tar --numeric-owner --owner=0 --group=0 -czf "$(PACKAGE_FILE)" -C "$(ARTIFACTS_DIR)" "$(APP_NAME)"

clean:
	rm -rf "$(ARTIFACTS_DIR)"
