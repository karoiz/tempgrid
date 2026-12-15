#!/bin/sh
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
# Installs the TempGrid Tuya cloud collector on Linux with systemd
# (Debian, Ubuntu, Raspberry Pi OS and similar).
#
# Run from the unpacked collector folder:
#   sudo sh install/install-linux.sh
#
# Creates: system user 'tempgrid', /opt/tempgrid/tuya-cloud (code + venv),
# /etc/tempgrid/tuya-cloud.json (config), systemd unit tuya-cloud-collector.
# Safe to run again: an existing config is never overwritten.
# Autostart is never enabled here - that is a deliberate step for the admin
# (the Message Service delivers a project's messages to one connected client
# only, so a second collector on the same project would receive nothing).
# When run again as an update, a running collector is restarted with the new
# code and the autostart setting stays as it was.

set -eu

INSTALL_DIR=/opt/tempgrid/tuya-cloud
VENV_DIR=$INSTALL_DIR/venv
CONFIG_DIR=/etc/tempgrid
CONFIG_FILE=$CONFIG_DIR/tuya-cloud.json
SERVICE_NAME=tuya-cloud-collector
SERVICE_USER=tempgrid
SOURCE_DIR=$(cd "$(dirname "$0")/.." && pwd)

if [ "$(id -u)" != "0" ]
then
	echo "Run as root (sudo)."
	exit 1
fi

if ! command -v systemctl >/dev/null 2>&1
then
	echo "systemd not found. Install manually - see README.md."
	exit 1
fi

# Is the collector running now (i.e. this is an update)?
WAS_RUNNING=0
if systemctl is-active --quiet "$SERVICE_NAME"
then
	WAS_RUNNING=1
fi

# --- Python with venv ------------------------------------------------------
if ! python3 -c "import venv, ensurepip" >/dev/null 2>&1
then
	if command -v apt-get >/dev/null 2>&1
	then
		echo "== installing python3-venv"
		apt-get update
		apt-get install -y python3 python3-venv
	else
		echo "Python 3 with the 'venv' module is required."
		exit 1
	fi
fi

if ! python3 -c "import sys; sys.exit(sys.version_info < (3, 13))"
then
	echo "Python 3.13 or newer is required (Debian 13, Raspberry Pi OS based on Debian 13, Ubuntu 25.04 or newer)."
	exit 1
fi

# --- user and folders ------------------------------------------------------
if ! id "$SERVICE_USER" >/dev/null 2>&1
then
	echo "== creating system user $SERVICE_USER"
	useradd --system --no-create-home --shell /usr/sbin/nologin "$SERVICE_USER"
fi

echo "== copying collector to $INSTALL_DIR"
mkdir -p "$INSTALL_DIR/tools"
cp "$SOURCE_DIR/tuya_cloud_collector.py" "$INSTALL_DIR/"
cp "$SOURCE_DIR/tools/list_devices.py" "$INSTALL_DIR/tools/"
cp "$SOURCE_DIR/config.example.json" "$INSTALL_DIR/"
cp "$SOURCE_DIR/requirements.txt" "$INSTALL_DIR/"
cp "$SOURCE_DIR/README.md" "$INSTALL_DIR/" 2>/dev/null || true
chmod 755 "$INSTALL_DIR/tuya_cloud_collector.py" "$INSTALL_DIR/tools/list_devices.py"

# --- virtual environment ---------------------------------------------------
if [ ! -x "$VENV_DIR/bin/python" ]
then
	echo "== creating virtual environment"
	python3 -m venv "$VENV_DIR"
fi
"$VENV_DIR/bin/pip" install --upgrade pip >/dev/null

echo "== installing websocket-client and pycryptodomex"
"$VENV_DIR/bin/pip" install --upgrade --no-deps -r "$INSTALL_DIR/requirements.txt"

# --- configuration ---------------------------------------------------------
mkdir -p "$CONFIG_DIR"
if [ ! -f "$CONFIG_FILE" ]
then
	cp "$SOURCE_DIR/config.example.json" "$CONFIG_FILE"
	echo "== created $CONFIG_FILE from the example - EDIT IT before starting"
fi
chown root:"$SERVICE_USER" "$CONFIG_DIR" "$CONFIG_FILE"
chmod 750 "$CONFIG_DIR"
chmod 640 "$CONFIG_FILE"

# --- service ---------------------------------------------------------------
echo "== installing systemd unit $SERVICE_NAME (autostart not changed)"
cp "$SOURCE_DIR/service/systemd/$SERVICE_NAME.service" "/etc/systemd/system/$SERVICE_NAME.service"
systemctl daemon-reload

echo "== checking Python modules"
# Everything the collector needs at run time: the WebSocket client, AES-GCM,
# and for sending - urllib, ssl (https://) and the idna codec (host name lookup).
REQUIRED_MODULES="websocket, Cryptodome.Cipher.AES, urllib.request, ssl, encodings.idna"
if ! "$VENV_DIR/bin/python" -c "import $REQUIRED_MODULES" >/dev/null 2>&1
then
	echo "ERROR: a Python module is missing:"
	"$VENV_DIR/bin/python" -c "import $REQUIRED_MODULES"
	exit 1
fi

# tools/list_devices.py runs with the system python3 (see README) and needs only the standard
# library; --help fails when one of the modules it imports is missing.
if ! python3 "$INSTALL_DIR/tools/list_devices.py" --help >/dev/null 2>&1
then
	echo "ERROR: tools/list_devices.py cannot start:"
	python3 "$INSTALL_DIR/tools/list_devices.py" --help >/dev/null
	exit 1
fi

if [ "$WAS_RUNNING" = "1" ]
then
	systemctl restart "$SERVICE_NAME"
	echo
	echo "Updated and restarted. Autostart was not changed. Logs: sudo journalctl -u $SERVICE_NAME -f"
else
	echo
	echo "Installed, NOT started, autostart OFF. Next steps:"
	echo "  1. sudo nano $CONFIG_FILE"
	echo "  2. sudo -u $SERVICE_USER python3 $INSTALL_DIR/tools/list_devices.py --config $CONFIG_FILE"
	echo "  3. sudo -u $SERVICE_USER $VENV_DIR/bin/python $INSTALL_DIR/tuya_cloud_collector.py --config $CONFIG_FILE --check"
	echo "  4. sudo systemctl start $SERVICE_NAME"
	echo "  5. sudo systemctl enable $SERVICE_NAME      (start automatically at boot)"
fi
