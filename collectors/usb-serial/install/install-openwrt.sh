#!/bin/sh
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
# Installs the TempGrid USB serial collector on OpenWrt 25.x or newer (apk).
#
# Run on the router from the unpacked collector folder:
#   sh install/install-openwrt.sh
#
# Safe to run again: an existing config is never overwritten.
# Autostart is never enabled here - that is a deliberate step for the admin.
# When run again as an update, a running collector is restarted with the new
# code and the autostart setting stays as it was.

set -eu

INSTALL_DIR=/opt/tempgrid/usb-serial
CONFIG_DIR=/etc/tempgrid
CONFIG_FILE=$CONFIG_DIR/usb-serial.conf
SERVICE_NAME=usb-serial-collector
SCRIPT_NAME=usb_serial_collector.sh
CA_BUNDLE_FILE=/etc/ssl/certs/ca-certificates.crt
SOURCE_DIR=$(cd "$(dirname "$0")/.." && pwd)

if [ "$(id -u)" != "0" ]; then
	echo "Run as root."
	exit 1
fi

# Is the collector running now (i.e. this is an update)?
WAS_RUNNING=0
if [ -x "/etc/init.d/$SERVICE_NAME" ] && "/etc/init.d/$SERVICE_NAME" running >/dev/null 2>&1; then
	WAS_RUNNING=1
fi

if ! command -v apk >/dev/null 2>&1; then
	echo "apk not found - OpenWrt 25.x or newer is required."
	exit 1
fi

for required_tool in stty awk readlink; do
	if ! command -v "$required_tool" >/dev/null 2>&1; then
		echo "'$required_tool' not found - it is part of the standard OpenWrt BusyBox."
		exit 1
	fi
done

# curl sends the samples; ca-bundle holds the root certificates it needs
# for an https:// portal address. Each one may be missing on its own.
MISSING_PACKAGES=""
if ! command -v curl >/dev/null 2>&1; then
	MISSING_PACKAGES="$MISSING_PACKAGES curl"
fi
if [ ! -s "$CA_BUNDLE_FILE" ]; then
	MISSING_PACKAGES="$MISSING_PACKAGES ca-bundle"
fi
if [ -n "$MISSING_PACKAGES" ]; then
	echo "== installing$MISSING_PACKAGES"
	apk update >/dev/null
	apk add $MISSING_PACKAGES
fi

echo "== copying collector to $INSTALL_DIR"
mkdir -p "$INSTALL_DIR"
cp "$SOURCE_DIR/$SCRIPT_NAME" "$INSTALL_DIR/"
cp "$SOURCE_DIR/config.example.conf" "$INSTALL_DIR/"
cp "$SOURCE_DIR/README.md" "$INSTALL_DIR/" 2>/dev/null || true
chmod 755 "$INSTALL_DIR/$SCRIPT_NAME"

mkdir -p "$CONFIG_DIR"
if [ ! -f "$CONFIG_FILE" ]; then
	cp "$SOURCE_DIR/config.example.conf" "$CONFIG_FILE"
	echo "== created $CONFIG_FILE from the example - EDIT IT before starting"
fi
chmod 600 "$CONFIG_FILE"

# Keep the config across sysupgrade.
if ! grep -q "^$CONFIG_DIR/" /etc/sysupgrade.conf 2>/dev/null; then
	echo "$CONFIG_DIR/" >> /etc/sysupgrade.conf
fi

echo "== installing service /etc/init.d/$SERVICE_NAME (autostart not changed)"
cp "$SOURCE_DIR/service/openwrt/$SERVICE_NAME" "/etc/init.d/$SERVICE_NAME"
chmod 755 "/etc/init.d/$SERVICE_NAME"

echo "== USB serial ports now:"
"$INSTALL_DIR/$SCRIPT_NAME" --list-ports

if [ "$WAS_RUNNING" = "1" ]; then
	"/etc/init.d/$SERVICE_NAME" restart
	echo
	echo "Updated and restarted. Autostart was not changed. Logs: logread -e usb_serial_collector"
else
	echo
	echo "Installed, NOT started, autostart OFF. Next steps:"
	echo "  1. vi $CONFIG_FILE        (port from the list above, sensor name, portal, key)"
	echo "  2. $INSTALL_DIR/$SCRIPT_NAME --once --dry-run -v      (reads one frame, sends nothing)"
	echo "  3. $INSTALL_DIR/$SCRIPT_NAME --once                   (sends one sample, expect exit status 0)"
	echo "  4. /etc/init.d/$SERVICE_NAME start"
	echo "  5. /etc/init.d/$SERVICE_NAME enable      (start automatically at boot)"
fi
