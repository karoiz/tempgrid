#!/bin/sh
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
# Installs the TempGrid USB serial collector on Linux with systemd
# (Debian, Ubuntu, Raspberry Pi OS and similar).
#
# Run from the unpacked collector folder:
#   sudo sh install/install-linux.sh
#
# Creates: system user 'tempgrid' (member of 'dialout' for the serial ports),
# /opt/tempgrid/usb-serial (code), /etc/tempgrid/usb-serial.conf (config),
# systemd unit usb-serial-collector.
# Safe to run again: an existing config is never overwritten.
# Autostart is never enabled here - that is a deliberate step for the admin.
# When run again as an update, a running collector is restarted with the new
# code and the autostart setting stays as it was.

set -eu

INSTALL_DIR=/opt/tempgrid/usb-serial
CONFIG_DIR=/etc/tempgrid
CONFIG_FILE=$CONFIG_DIR/usb-serial.conf
SERVICE_NAME=usb-serial-collector
SERVICE_USER=tempgrid
SERIAL_GROUP=dialout
SCRIPT_NAME=usb_serial_collector.sh
SOURCE_DIR=$(cd "$(dirname "$0")/.." && pwd)

if [ "$(id -u)" != "0" ]; then
	echo "Run as root (sudo)."
	exit 1
fi

if ! command -v systemctl >/dev/null 2>&1; then
	echo "systemd not found. Install manually - see README.md."
	exit 1
fi

# Is the collector running now (i.e. this is an update)?
WAS_RUNNING=0
if systemctl is-active --quiet "$SERVICE_NAME"; then
	WAS_RUNNING=1
fi

if ! command -v curl >/dev/null 2>&1; then
	if command -v apt-get >/dev/null 2>&1; then
		echo "== installing curl"
		apt-get update
		apt-get install -y curl
	else
		echo "curl is required."
		exit 1
	fi
fi

# --- user and folders ------------------------------------------------------
if ! id "$SERVICE_USER" >/dev/null 2>&1; then
	echo "== creating system user $SERVICE_USER"
	useradd --system --no-create-home --shell /usr/sbin/nologin "$SERVICE_USER"
fi
if getent group "$SERIAL_GROUP" >/dev/null 2>&1; then
	usermod --append --groups "$SERIAL_GROUP" "$SERVICE_USER"
fi

echo "== copying collector to $INSTALL_DIR"
mkdir -p "$INSTALL_DIR"
cp "$SOURCE_DIR/$SCRIPT_NAME" "$INSTALL_DIR/"
cp "$SOURCE_DIR/config.example.conf" "$INSTALL_DIR/"
cp "$SOURCE_DIR/README.md" "$INSTALL_DIR/" 2>/dev/null || true
chmod 755 "$INSTALL_DIR/$SCRIPT_NAME"

# --- configuration ---------------------------------------------------------
mkdir -p "$CONFIG_DIR"
if [ ! -f "$CONFIG_FILE" ]; then
	cp "$SOURCE_DIR/config.example.conf" "$CONFIG_FILE"
	echo "== created $CONFIG_FILE from the example - EDIT IT before starting"
fi
chown root:"$SERVICE_USER" "$CONFIG_DIR" "$CONFIG_FILE"
chmod 750 "$CONFIG_DIR"
chmod 640 "$CONFIG_FILE"

# --- service ---------------------------------------------------------------
echo "== installing systemd unit $SERVICE_NAME (autostart not changed)"
cp "$SOURCE_DIR/service/systemd/$SERVICE_NAME.service" "/etc/systemd/system/$SERVICE_NAME.service"
systemctl daemon-reload

echo "== USB serial ports now:"
"$INSTALL_DIR/$SCRIPT_NAME" --list-ports

if [ "$WAS_RUNNING" = "1" ]; then
	systemctl restart "$SERVICE_NAME"
	echo
	echo "Updated and restarted. Autostart was not changed. Logs: journalctl -u $SERVICE_NAME -f"
else
	echo
	echo "Installed, NOT started, autostart OFF. Next steps:"
	echo "  1. sudo nano $CONFIG_FILE        (port from the list above, sensor name, portal, key)"
	echo "  2. sudo -u $SERVICE_USER $INSTALL_DIR/$SCRIPT_NAME --config $CONFIG_FILE --once --dry-run -v      (reads one frame, sends nothing)"
	echo "  3. sudo -u $SERVICE_USER $INSTALL_DIR/$SCRIPT_NAME --config $CONFIG_FILE --once                   (sends one sample, expect exit status 0)"
	echo "  4. sudo systemctl start $SERVICE_NAME"
	echo "  5. sudo systemctl enable $SERVICE_NAME      (start automatically at boot)"
fi
