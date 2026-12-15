#!/bin/sh
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
# Installs the TempGrid Tuya cloud collector on OpenWrt 25.x or newer (apk).
#
# Run on the router from the unpacked collector folder:
#   sh install/install-openwrt.sh [--keep-pip]
#
#   --keep-pip   keep pip after installing websocket-client. By default pip is
#                removed again, together with the full Python it pulls in.
#
# Safe to run again: an existing config is never overwritten.
# Autostart is never enabled here - that is a deliberate step for the admin
# (the Message Service delivers a project's messages to one connected client
# only, so a second collector on the same project would receive nothing).
# When run again as an update, a running collector is restarted with the new
# code and the autostart setting stays as it was.

set -eu

INSTALL_DIR=/opt/tempgrid/tuya-cloud
CONFIG_DIR=/etc/tempgrid
CONFIG_FILE=$CONFIG_DIR/tuya-cloud.json
SERVICE_NAME=tuya-cloud-collector
SOURCE_DIR=$(cd "$(dirname "$0")/.." && pwd)

REMOVE_PIP=1
for argument in "$@"
do
	case "$argument" in
		--keep-pip)
			REMOVE_PIP=0
			;;
		*)
			echo "unknown option: $argument"
			exit 1
			;;
	esac
done

if [ "$(id -u)" != "0" ]
then
	echo "Run as root."
	exit 1
fi

if ! command -v apk >/dev/null 2>&1
then
	echo "apk not found - OpenWrt 25.x or newer is required."
	exit 1
fi

# Is the collector running now (i.e. this is an update)? Ask procd through
# the init script of a previous installation, if there is one.
WAS_RUNNING=0
if [ -x "/etc/init.d/$SERVICE_NAME" ] && "/etc/init.d/$SERVICE_NAME" running >/dev/null 2>&1
then
	WAS_RUNNING=1
fi

echo "== updating package lists"
apk update >/dev/null

echo "== installing Python packages"
# python3-urllib: HTTP client used to send samples (and by tools/list_devices.py).
# python3-openssl: the 'ssl' module, needed for wss:// and an https:// portal URL.
# python3-codecs: the 'idna' codec, needed to resolve host names.
#   It otherwise arrives only as a dependency of pip and disappears with it.
# python3-logging: imported by websocket-client.
# python3-cryptodomex: AES-GCM for the Message Service messages.
apk add python3-light python3-logging python3-urllib python3-openssl python3-codecs python3-cryptodomex python3-pip

if ! python3 -c "import sys; sys.exit(sys.version_info < (3, 13))"
then
	echo "ERROR: Python 3.13 or newer is required."
	exit 1
fi

echo "== installing websocket-client (pure Python, no dependencies)"
PIP_FLAGS="--no-deps"
if pip3 install --help 2>/dev/null | grep -q -- "--break-system-packages"
then
	PIP_FLAGS="$PIP_FLAGS --break-system-packages"
fi
pip3 install $PIP_FLAGS --upgrade websocket-client

if [ "$REMOVE_PIP" = "1" ]
then
	echo "== removing pip"
	apk del python3-pip || true
fi

echo "== copying collector to $INSTALL_DIR"
mkdir -p "$INSTALL_DIR/tools"
cp "$SOURCE_DIR/tuya_cloud_collector.py" "$INSTALL_DIR/"
cp "$SOURCE_DIR/tools/list_devices.py" "$INSTALL_DIR/tools/"
cp "$SOURCE_DIR/config.example.json" "$INSTALL_DIR/"
cp "$SOURCE_DIR/README.md" "$INSTALL_DIR/" 2>/dev/null || true
chmod 755 "$INSTALL_DIR/tuya_cloud_collector.py" "$INSTALL_DIR/tools/list_devices.py"

mkdir -p "$CONFIG_DIR"
if [ ! -f "$CONFIG_FILE" ]
then
	cp "$SOURCE_DIR/config.example.json" "$CONFIG_FILE"
	echo "== created $CONFIG_FILE from the example - EDIT IT before starting"
fi
chmod 600 "$CONFIG_FILE"

# Keep the config across sysupgrade.
if ! grep -q "^$CONFIG_DIR/" /etc/sysupgrade.conf 2>/dev/null
then
	echo "$CONFIG_DIR/" >> /etc/sysupgrade.conf
fi

echo "== installing service /etc/init.d/$SERVICE_NAME (autostart not changed)"
cp "$SOURCE_DIR/service/openwrt/$SERVICE_NAME" "/etc/init.d/$SERVICE_NAME"
chmod 755 "/etc/init.d/$SERVICE_NAME"

echo "== checking Python modules"
# Everything the collector needs at run time: the WebSocket client, AES-GCM,
# and for sending - urllib, ssl (https://) and the idna codec (host name lookup).
REQUIRED_MODULES="websocket, Cryptodome.Cipher.AES, urllib.request, ssl, encodings.idna"
if ! python3 -c "import $REQUIRED_MODULES" >/dev/null 2>&1
then
	echo "ERROR: a Python module is missing:"
	python3 -c "import $REQUIRED_MODULES"
	exit 1
fi

# tools/list_devices.py runs with python3 and needs only the standard
# library; --help fails when one of the modules it imports is missing.
if ! python3 "$INSTALL_DIR/tools/list_devices.py" --help >/dev/null 2>&1
then
	echo "ERROR: tools/list_devices.py cannot start:"
	python3 "$INSTALL_DIR/tools/list_devices.py" --help >/dev/null
	exit 1
fi

if [ "$WAS_RUNNING" = "1" ]
then
	"/etc/init.d/$SERVICE_NAME" restart
	echo
	echo "Updated and restarted. Autostart was not changed. Logs: logread -e tuya_cloud_collector"
else
	echo
	echo "Installed, NOT started, autostart OFF. Next steps:"
	echo "  1. vi $CONFIG_FILE"
	echo "  2. python3 $INSTALL_DIR/tools/list_devices.py --config $CONFIG_FILE"
	echo "  3. python3 $INSTALL_DIR/tuya_cloud_collector.py --check"
	echo "  4. /etc/init.d/$SERVICE_NAME start"
	echo "  5. /etc/init.d/$SERVICE_NAME enable      (start automatically at boot)"
fi
