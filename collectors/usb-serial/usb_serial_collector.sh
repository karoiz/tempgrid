#!/bin/sh
# SPDX-FileCopyrightText: 2026 Karol Dudek <karoiz@sli.pl>
# SPDX-License-Identifier: AGPL-3.0-only
#
# TempGrid collector for temperature sensors on a USB serial port.
#
# The sensor sends a text frame by itself (e.g. "*B1E1+000.7" every 10 s).
# The collector keeps the port open, checks every frame and sends the newest
# valid temperature to the portal once per SEND_INTERVAL_SECONDS.
#
# Plain POSIX sh: runs in BusyBox ash (OpenWrt) and in dash/bash (Debian,
# Raspberry Pi OS). Needs stty, awk, readlink and curl.
#
# Usage:
#   usb_serial_collector.sh [-c FILE] [-v]   run (service mode)
#   usb_serial_collector.sh --list-ports     show USB serial ports
#   usb_serial_collector.sh --once [--dry-run]
#                                            read one frame per sensor,
#                                            send it (or just print it)
#   usb_serial_collector.sh --version        print the version

set -u

# Release of TempGrid (one version for the whole repository, see CHANGELOG.md).
VERSION=1.0.0

DEFAULT_CONFIG_FILE=/etc/tempgrid/usb-serial.conf
LOCAL_CONFIG_NAME=config.local.conf

# Portal protocol (docs/protocol.md)
REQUEST_TIMEOUT_SECONDS=15
MAX_ATTEMPTS=3                       # attempts per sample, the first one included
RETRY_DELAY_SECONDS=5
TEMPERATURE_MIN_CELSIUS=-100
TEMPERATURE_MAX_CELSIUS=200
TEMPERATURE_DECIMALS=2               # temperatures are sent with at most 2 decimal places
SENSOR_NAME_MAX_LENGTH=40
NO_RESPONSE_STATUS=000               # curl's %{http_code} when no HTTP answer came

# Serial port behaviour
READ_TIMEOUT_SECONDS=5               # one read waits at most 5 s for data
NO_FRAME_TIMEOUT_SECONDS=60          # reopen the port after 60 s without a valid frame
PORT_RETRY_DELAY_SECONDS=30          # wait before looking for a missing port again
READ_ERROR_PAUSE_SECONDS=1           # avoids a busy loop when the port returns errors
DRAIN_SILENCE_SECONDS=1              # buffered data ends after 1 s without a byte
DRAIN_MAX_SECONDS=3                  # stop draining a port that never goes quiet
USB_INTERFACE_SUFFIX=":1.0"          # first interface of a USB device
DECISECONDS_PER_SECOND=10            # stty "time" is given in tenths of a second
LINE_KEEP_READING=255                # handle_line: go on reading (0/1 = --once result)

# Defaults for settings that the config file may leave out
SEND_INTERVAL_SECONDS=600
BAUD_RATE=9600
FRAME_PREFIX=""

CARRIAGE_RETURN=$(printf '\r')

verbose=0
mode=run
dry_run=0
config_file=""

# --- logging ------------------------------------------------------------------

log()
{
	echo "$*"
}

log_verbose()
{
	if [ "$verbose" = "1" ]
	then
		echo "$*"
	fi
}

fail()
{
	echo "ERROR: $*" >&2
	exit 1
}

usage()
{
	sed -n '5,/^$/s/^# \{0,1\}//p' "$0"
	exit "$1"
}

# Seconds since boot. Unlike the wall clock it never jumps: a router without
# a battery-backed clock starts with a wrong date that NTP corrects later.
monotonic_seconds()
{
	read -r uptime_text idle_text </proc/uptime
	echo "${uptime_text%%.*}"
}

# --- configuration ------------------------------------------------------------

find_config_file()
{
	if [ -n "$config_file" ]
	then
		echo "$config_file"
		return
	fi
	if [ -f "$DEFAULT_CONFIG_FILE" ]
	then
		echo "$DEFAULT_CONFIG_FILE"
		return
	fi
	script_dir=$(cd "$(dirname "$0")" && pwd)
	echo "$script_dir/$LOCAL_CONFIG_NAME"
}

is_whole_number()
{
	case $1 in
		'' | *[!0-9]*)
			return 1
			;;
	esac
	return 0
}

# Sensor name rules from the protocol: lowercase words of a-z and 0-9,
# joined by single hyphens, 1-40 characters.
is_valid_sensor_name()
{
	sensor_name_to_check=$1
	if [ "${#sensor_name_to_check}" -lt 1 ] || [ "${#sensor_name_to_check}" -gt "$SENSOR_NAME_MAX_LENGTH" ]
	then
		return 1
	fi
	case $sensor_name_to_check in
		*[!a-z0-9-]* | -* | *- | *--*)
			return 1
			;;
	esac
	return 0
}

# The portal key consists of letters A-Z, a-z and digits only. It goes into
# the URL as it is, so any other character would break it.
is_valid_api_key()
{
	case $1 in
		'' | *[!A-Za-z0-9]*)
			return 1
			;;
	esac
	return 0
}

# A port is either a device path (/dev/ttyUSB0, /dev/serial/by-id/...) or a
# USB port path as shown by --list-ports (e.g. 1-1.3.4 or 1-1.3.4:1.0).
is_valid_port()
{
	case $1 in
		/*)
			return 0
			;;
		'' | *[!0-9.:-]*)
			return 1
			;;
	esac
	return 0
}

# USB port paths name the first interface unless they give one, so
# 1-1.3.4 and 1-1.3.4:1.0 are the same port.
normalize_port()
{
	case $1 in
		/* | *:*)
			echo "$1"
			;;
		*)
			echo "$1$USB_INTERFACE_SUFFIX"
			;;
	esac
}

# Prints the lines of SENSORS without empty lines and comments.
list_sensor_lines()
{
	while read -r listed_port listed_rest
	do
		if [ -z "$listed_port" ]
		then
			continue
		fi
		case $listed_port in
			'#'*)
				continue
				;;
		esac
		echo "$listed_port $listed_rest"
	done <<EOF_SENSORS
$SENSORS
EOF_SENSORS
}

check_portal_url()
{
	# The collector appends the query string itself.
	case $PORTAL_URL in
		*[?#]*)
			fail "PORTAL_URL must be the portal address only, without ? or #: $PORTAL_URL"
			;;
	esac
	case $PORTAL_URL in
		https://?*)
			;;
		http://?*)
			log "warning: PORTAL_URL uses http:// - the key travels in clear text, use https://"
			;;
		*)
			fail "PORTAL_URL must start with https:// (e.g. https://your-domain/): $PORTAL_URL"
			;;
	esac
}

check_sensor_lines()
{
	sensor_count=0
	seen_ports=" "
	seen_names=" "
	while read -r sensor_port sensor_name extra_field
	do
		if [ -z "$sensor_port" ]
		then
			continue
		fi
		if [ -z "$sensor_name" ] || [ -n "$extra_field" ]
		then
			fail "SENSORS line must be '<port> <sensor-name>': $sensor_port $sensor_name $extra_field"
		fi
		if ! is_valid_port "$sensor_port"
		then
			fail "invalid port '$sensor_port' (use /dev/... or a USB port path such as 1-1.3.4)"
		fi
		if ! is_valid_sensor_name "$sensor_name"
		then
			fail "invalid sensor name '$sensor_name' (lowercase a-z, 0-9, single hyphens, 1-$SENSOR_NAME_MAX_LENGTH chars)"
		fi
		normalized_port=$(normalize_port "$sensor_port")
		case $seen_ports in
			*" $normalized_port "*)
				fail "port '$sensor_port' is listed twice in SENSORS (one port, one sensor)"
				;;
		esac
		case $seen_names in
			*" $sensor_name "*)
				fail "sensor name '$sensor_name' is listed twice in SENSORS (each sensor needs its own name)"
				;;
		esac
		seen_ports="$seen_ports$normalized_port "
		seen_names="$seen_names$sensor_name "
		sensor_count=$((sensor_count + 1))
	done <<EOF_SENSOR_LINES
$(list_sensor_lines)
EOF_SENSOR_LINES
	if [ "$sensor_count" -eq 0 ]
	then
		fail "no sensors in SENSORS in $config_path"
	fi
}

load_config()
{
	config_path=$(find_config_file)
	if [ ! -f "$config_path" ]
	then
		fail "config file not found: $config_path (copy config.example.conf)"
	fi
	PORTAL_URL=""
	API_KEY=""
	SENSORS=""
	# '.' looks up a name without a slash in PATH, not in the current folder.
	case $config_path in
		*/*)
			;;
		*)
			config_path="./$config_path"
			;;
	esac
	# The config file is a shell fragment owned by root.
	. "$config_path"

	if [ -z "$PORTAL_URL" ]
	then
		fail "PORTAL_URL is not set in $config_path"
	fi
	check_portal_url
	if [ -z "$API_KEY" ]
	then
		fail "API_KEY is not set in $config_path"
	fi
	if ! is_valid_api_key "$API_KEY"
	then
		fail "API_KEY must be the portal's API_KEY: letters and digits only"
	fi
	if ! is_whole_number "$SEND_INTERVAL_SECONDS"
	then
		fail "SEND_INTERVAL_SECONDS must be a whole number of seconds"
	fi
	if ! is_whole_number "$BAUD_RATE"
	then
		fail "BAUD_RATE must be a whole number"
	fi

	check_sensor_lines
	log_verbose "config: $config_path, $sensor_count sensor(s)"
}

# --- serial ports ---------------------------------------------------------------

# Prints the /dev path of the given port, or fails when it is not present now.
resolve_device()
{
	port_to_resolve=$1
	case $port_to_resolve in
		/*)
			if [ -c "$port_to_resolve" ]
			then
				echo "$port_to_resolve"
				return 0
			fi
			return 1
			;;
	esac
	interface_id=$(normalize_port "$port_to_resolve")
	interface_dir="/sys/bus/usb/devices/$interface_id"
	# USB serial converters (ttyUSB) sit directly in the interface folder,
	# CDC ACM devices (ttyACM) in its tty/ subfolder.
	for tty_dir in "$interface_dir"/ttyUSB* "$interface_dir"/tty/ttyACM*
	do
		if [ -e "$tty_dir" ]
		then
			device_path="/dev/$(basename "$tty_dir")"
			if [ -c "$device_path" ]
			then
				echo "$device_path"
				return 0
			fi
		fi
	done
	return 1
}

read_sysfs_value()
{
	if [ -r "$1" ]
	then
		cat "$1"
	else
		echo "?"
	fi
}

list_ports()
{
	found_port=0
	for tty_class_dir in /sys/class/tty/ttyUSB* /sys/class/tty/ttyACM*
	do
		if [ ! -e "$tty_class_dir/device" ]
		then
			continue
		fi
		found_port=1
		tty_name=$(basename "$tty_class_dir")
		# Walk up from the tty device to the USB interface (a folder named like 1-1.3.4:1.0).
		interface_dir=$(readlink -f "$tty_class_dir/device")
		while [ "$interface_dir" != "/" ]
		do
			case $(basename "$interface_dir") in
				*:*)
					break
					;;
			esac
			interface_dir=$(dirname "$interface_dir")
		done
		usb_device_dir=$(dirname "$interface_dir")
		vendor_id=$(read_sysfs_value "$usb_device_dir/idVendor")
		product_id=$(read_sysfs_value "$usb_device_dir/idProduct")
		manufacturer=$(read_sysfs_value "$usb_device_dir/manufacturer")
		product=$(read_sysfs_value "$usb_device_dir/product")
		usb_port_path=$(basename "$usb_device_dir")
		printf '/dev/%-9s %s:%s  port %-12s %s %s\n' "$tty_name" "$vendor_id" "$product_id" "$usb_port_path" "$manufacturer" "$product"
	done
	if [ "$found_port" = "0" ]
	then
		echo "No USB serial ports (ttyUSB*, ttyACM*) found."
	fi
}

# Shells differ in how a read can time out, so the collector notices a
# sensor that stopped sending:
# - BusyBox ash and bash have "read -t" (BusyBox waits in poll(), which
#   ignores the terminal's own timeout);
# - dash has no "read -t", but its read() returns after the terminal's
#   "time N" (non-canonical mode, "min 0").
# Both are set up, so either way a read ends after a few seconds of silence.
detect_read_timeout()
{
	if (read -t 1 probe_line </dev/null) 2>/dev/null
	then
		read_has_timeout=1
	elif [ $? -eq 1 ]
	then
		# Status 1 = end of input: -t was accepted.
		read_has_timeout=1
	else
		read_has_timeout=0
	fi
}

# Reads one line from the port (fd 3) into received_line.
read_port_line()
{
	timeout_seconds=$1
	received_line=""
	if [ "$read_has_timeout" = "1" ]
	then
		IFS= read -r -t "$timeout_seconds" received_line <&3
	else
		IFS= read -r received_line <&3
	fi
}

set_read_timeout()
{
	stty -F "$1" min 0 time $(($2 * DECISECONDS_PER_SECOND))
}

# Opens the device as file descriptor 3 and sets the line parameters
# (8 data bits, no parity, 1 stop bit, no echo, no line editing).
# icrnl turns CR into LF: many sensors end a frame with CR only, and read
# needs LF. With CR LF endings this gives an extra empty line, which is skipped.
# The port stays open, so the settings stay in force.
# Returns 1 when the device cannot be opened, 2 when the settings fail.
open_port()
{
	device_to_open=$1
	if ! exec 3<"$device_to_open"
	then
		return 1
	fi
	if ! stty -F "$device_to_open" "$BAUD_RATE" raw icrnl -echo cs8 -parenb -cstopb clocal
	then
		exec 3<&-
		return 2
	fi
	return 0
}

# Throws away what is already waiting in the port: old frames left in the
# buffers and a frame cut in half because the port was opened in its middle.
# Reads until the line is quiet for DRAIN_SILENCE_SECONDS.
drain_port()
{
	drain_sensor=$1
	drain_device=$2
	if ! set_read_timeout "$drain_device" "$DRAIN_SILENCE_SECONDS"
	then
		return 1
	fi
	drain_start_time=$(monotonic_seconds)
	while true
	do
		if ! read_port_line "$DRAIN_SILENCE_SECONDS" && [ -z "$received_line" ]
		then
			break
		fi
		log_verbose "$drain_sensor: discarded buffered line '$received_line'"
		if [ $(($(monotonic_seconds) - drain_start_time)) -ge "$DRAIN_MAX_SECONDS" ]
		then
			break
		fi
	done
	set_read_timeout "$drain_device" "$READ_TIMEOUT_SECONDS"
}

close_port()
{
	exec 3<&-
}

# --- frames -------------------------------------------------------------------

# A signed decimal number as the sensor sends it: +000.7, -001.2, 21, 21.5
is_signed_decimal()
{
	unsigned_number=${1#[+-]}
	case $unsigned_number in
		'' | .* | *. | *.*.* | *[!0-9.]*)
			return 1
			;;
	esac
	return 0
}

# Prints the temperature for the portal (no '+', no leading or trailing
# zeros, at most TEMPERATURE_DECIMALS decimal places), or fails when the
# line is not a valid frame.
parse_frame()
{
	frame_line=${1%"$CARRIAGE_RETURN"}
	frame_value=${frame_line#"$FRAME_PREFIX"}
	if [ -n "$FRAME_PREFIX" ] && [ "$frame_value" = "$frame_line" ]
	then
		return 1
	fi
	if ! is_signed_decimal "$frame_value"
	then
		return 1
	fi
	awk -v value="$frame_value" -v minimum="$TEMPERATURE_MIN_CELSIUS" -v maximum="$TEMPERATURE_MAX_CELSIUS" \
		-v decimals="$TEMPERATURE_DECIMALS" '
		BEGIN {
			temperature = value + 0
			if (temperature < minimum || temperature > maximum) {
				exit 1
			}
			text = sprintf("%." decimals "f", temperature)
			if (index(text, ".") > 0) {
				sub(/0+$/, "", text)
				sub(/\.$/, "", text)
			}
			if (text == "-0") {
				text = "0"
			}
			print text
		}'
}

# --- sending --------------------------------------------------------------------

# Sends one sample with GET. Returns 0 when the portal accepted it; 1 when
# it was not sent, either after the retries (5xx, no response) or at once
# when retrying makes no sense (3xx, 4xx). curl's own error messages
# (timeout, DNS, TLS) go straight to stderr, i.e. to the log.
send_sample()
{
	target_sensor=$1
	temperature_to_send=$2
	if [ "$dry_run" = "1" ]
	then
		log "dry run: $target_sensor t=$temperature_to_send"
		return 0
	fi
	# Parameters in the order of docs/protocol.md; none needs URL encoding.
	sample_url="${PORTAL_URL}?k=$API_KEY&s=$target_sensor&t=$temperature_to_send"
	attempt=0
	while true
	do
		attempt=$((attempt + 1))
		curl_output=$(curl --silent --show-error --max-time "$REQUEST_TIMEOUT_SECONDS" \
			--write-out '\n%{http_code}' "$sample_url")
		http_status=${curl_output##*[!0-9]}
		response_text=$(echo "$curl_output" | head -n 1)
		if [ "$http_status" = "$NO_RESPONSE_STATUS" ]
		then
			response_summary="no response"
		elif [ -n "$response_text" ]
		then
			response_summary="HTTP $http_status $response_text"
		else
			response_summary="HTTP $http_status"
		fi
		case $http_status in
			2??)
				log_verbose "$target_sensor t=$temperature_to_send: $response_summary"
				return 0
				;;
			3??)
				log "$target_sensor t=$temperature_to_send: $response_summary - the portal redirects, check PORTAL_URL (https://, trailing /)"
				return 1
				;;
			4??)
				log "$target_sensor t=$temperature_to_send rejected: $response_summary"
				return 1
				;;
		esac
		# 5xx, timeout or no connection: retry.
		if [ "$attempt" -ge "$MAX_ATTEMPTS" ]
		then
			log "$target_sensor t=$temperature_to_send not sent after $attempt attempts: $response_summary"
			return 1
		fi
		sleep "$RETRY_DELAY_SECONDS"
	done
}

# --- main loop of one sensor ------------------------------------------------------

# Reads frames until the port disappears or stays silent too long.
read_frames()
{
	frames_sensor=$1
	frames_device=$2
	last_valid_frame_time=$(monotonic_seconds)
	rejected_line_reported=0
	while true
	do
		if read_port_line "$READ_TIMEOUT_SECONDS"
		then
			# A complete line. Empty ones come from CR LF endings.
			if [ -n "$received_line" ]
			then
				handle_line "$frames_sensor" "$received_line"
				line_result=$?
				if [ "$line_result" -ne "$LINE_KEEP_READING" ]
				then
					return "$line_result"
				fi
			fi
		else
			# Timeout, end of data or a read error. A line cut by the timeout
			# is never parsed: what is left of it could look like a number.
			if [ -n "$received_line" ]
			then
				log_verbose "$frames_sensor: incomplete line discarded '$received_line'"
			fi
			if [ ! -c "$frames_device" ]
			then
				log "$frames_sensor: $frames_device disappeared"
				return 1
			fi
			if [ -z "$received_line" ]
			then
				sleep "$READ_ERROR_PAUSE_SECONDS"
			fi
		fi
		silence_seconds=$(($(monotonic_seconds) - last_valid_frame_time))
		if [ "$silence_seconds" -ge "$NO_FRAME_TIMEOUT_SECONDS" ]
		then
			if [ "$mode" = "once" ]
			then
				log "$frames_sensor: no valid frame for $silence_seconds s on $frames_device"
			else
				log "$frames_sensor: no valid frame for $silence_seconds s on $frames_device, reopening"
			fi
			return 1
		fi
	done
}

# Checks one complete line and sends it when the interval has passed.
# Returns LINE_KEEP_READING, or in --once mode the result of the sending.
handle_line()
{
	line_sensor=$1
	line_text=$2
	if ! temperature=$(parse_frame "$line_text")
	then
		if [ "$rejected_line_reported" = "0" ] || [ "$verbose" = "1" ]
		then
			log "$line_sensor: rejected line '$line_text'"
			rejected_line_reported=1
		fi
		return "$LINE_KEEP_READING"
	fi
	last_valid_frame_time=$(monotonic_seconds)
	rejected_line_reported=0
	log_verbose "$line_sensor: frame '$line_text' -> $temperature"
	if ! is_send_due "$last_valid_frame_time"
	then
		return "$LINE_KEEP_READING"
	fi
	last_send_time=$last_valid_frame_time
	send_sample "$line_sensor" "$temperature"
	send_result=$?
	if [ "$mode" = "once" ]
	then
		return "$send_result"
	fi
	return "$LINE_KEEP_READING"
}

# The first valid frame is sent at once, later ones every SEND_INTERVAL_SECONDS.
is_send_due()
{
	if [ -z "$last_send_time" ]
	then
		return 0
	fi
	[ $(($1 - last_send_time)) -ge "$SEND_INTERVAL_SECONDS" ]
}

run_sensor()
{
	sensor_port=$1
	sensor_name=$2
	last_send_time=""
	port_missing_reported=0
	while true
	do
		if ! device=$(resolve_device "$sensor_port")
		then
			if [ "$mode" = "once" ]
			then
				log "$sensor_name: port $sensor_port not found"
				return 1
			fi
			if [ "$port_missing_reported" = "0" ]
			then
				log "$sensor_name: port $sensor_port not found, checking every $PORT_RETRY_DELAY_SECONDS s"
				port_missing_reported=1
			fi
			sleep "$PORT_RETRY_DELAY_SECONDS"
			continue
		fi
		port_missing_reported=0
		open_port "$device"
		open_result=$?
		if [ "$open_result" -ne 0 ]
		then
			if [ "$open_result" -eq 1 ]
			then
				log "$sensor_name: cannot open $device (no permission, or used by another program)"
			else
				log "$sensor_name: cannot set $BAUD_RATE baud on $device (check BAUD_RATE)"
			fi
			if [ "$mode" = "once" ]
			then
				return 1
			fi
			sleep "$PORT_RETRY_DELAY_SECONDS"
			continue
		fi
		if ! drain_port "$sensor_name" "$device"
		then
			log "$sensor_name: cannot set up $device"
			close_port
			if [ "$mode" = "once" ]
			then
				return 1
			fi
			sleep "$PORT_RETRY_DELAY_SECONDS"
			continue
		fi
		if [ "$device" = "$sensor_port" ]
		then
			log "$sensor_name: reading $device ($BAUD_RATE baud)"
		else
			log "$sensor_name: reading $device (USB port $sensor_port, $BAUD_RATE baud)"
		fi
		read_frames "$sensor_name" "$device"
		frames_result=$?
		close_port
		if [ "$mode" = "once" ]
		then
			return "$frames_result"
		fi
		sleep "$READ_ERROR_PAUSE_SECONDS"
	done
}

# --- start ------------------------------------------------------------------------

while [ $# -gt 0 ]
do
	case $1 in
		-c | --config)
			if [ $# -lt 2 ]
			then
				fail "$1 needs a file name"
			fi
			config_file=$2
			shift
			;;
		--list-ports)
			mode=list
			;;
		--once)
			mode=once
			;;
		--dry-run)
			dry_run=1
			;;
		-v | --verbose)
			verbose=1
			;;
		--version)
			echo "$VERSION"
			exit 0
			;;
		-h | --help)
			usage 0
			;;
		*)
			echo "unknown option: $1" >&2
			usage 1
			;;
	esac
	shift
done

if [ "$mode" = "list" ]
then
	list_ports
	exit 0
fi

load_config
detect_read_timeout
if [ "$dry_run" = "0" ] && ! command -v curl >/dev/null 2>&1
then
	fail "curl not found (OpenWrt: apk add curl, Debian: apt install curl)"
fi

sensor_pids=""
stop_sensors()
{
	if [ -n "$sensor_pids" ]
	then
		kill $sensor_pids 2>/dev/null
	fi
	exit 0
}
trap stop_sensors TERM INT HUP

once_failed=0
# One background process per sensor: each one owns its port.
while read -r sensor_port sensor_name
do
	if [ -z "$sensor_port" ]
	then
		continue
	fi
	run_sensor "$sensor_port" "$sensor_name" </dev/null &
	sensor_pids="$sensor_pids $!"
done <<EOF_SENSOR_LINES
$(list_sensor_lines)
EOF_SENSOR_LINES

for sensor_pid in $sensor_pids
do
	if ! wait "$sensor_pid"
	then
		once_failed=1
	fi
done

if [ "$mode" = "run" ]
then
	# The sensor loops never end by themselves; let procd / systemd restart us.
	log "sensor processes stopped unexpectedly, exiting"
	exit 1
fi
exit "$once_failed"
