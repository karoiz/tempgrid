# Tested devices

Devices that have been tested with TempGrid, and the collectors that can read them. Other devices of the same kind often work too; each collector's README describes what it needs from a device.

| Device | Kind | Collectors |
| --- | --- | --- |
| [WL-TH16-R2](#wl-th16-r2-weather-station) | Tuya Wi-Fi weather station, gateway for 433 MHz sensors | [tuya-local](../collectors/tuya-local/README.md), [tuya-cloud](../collectors/tuya-cloud/README.md) |
| [WL-TH6R](#wl-th6r-wireless-sensor) (indoor, waterproof outdoor) | 433 MHz wireless sensor, battery-powered | through the WL-TH16-R2 station: [tuya-local](../collectors/tuya-local/README.md), [tuya-cloud](../collectors/tuya-cloud/README.md) |
| [Papouch TMU](#papouch-tmu) | USB thermometer, text frames over a serial port | [usb-serial](../collectors/usb-serial/README.md) |

## WL-TH16-R2 weather station

![WL-TH16-R2 weather station, front with the display and back](images/devices/wl-th16-r2.jpg)

A Tuya Wi-Fi (2.4 GHz) station with a display, powered from 5 V USB. It measures the temperature and humidity in its own place and receives the readings of WL-TH6R wireless sensors over 433 MHz. In the Tuya / Smart Life app the station is the gateway and each sensor is its sub-device.

Two collectors can read it:

- **[tuya-local](../collectors/tuya-local/README.md)** (recommended) – connects to the station directly over the local network. It needs no cloud account and keeps working when the internet connection fails. It forwards the station's own temperature and the temperature and battery level of every sensor.
- **[tuya-cloud](../collectors/tuya-cloud/README.md)** – receives the same readings from the Tuya cloud. Use it when no machine on the station's local network can run a collector.

TempGrid stores temperatures and battery levels only; the humidity shown on the display is not forwarded.

## WL-TH6R wireless sensor

![WL-TH6R indoor sensor: front, open battery compartment, cover](images/devices/wl-th6r-indoor.jpg)

![WL-TH6R waterproof outdoor sensor: front, open battery compartment, back](images/devices/wl-th6r-outdoor.jpg)

A battery-powered (2 × AAA) temperature and humidity sensor that sends its readings over 433 MHz to the WL-TH16-R2 station, about every 5 minutes. It comes in two variants: indoor, and waterproof outdoor with a lanyard. Both work the same way.

The sensor has no Wi-Fi: it is read through the station, by [tuya-local](../collectors/tuya-local/README.md) or [tuya-cloud](../collectors/tuya-cloud/README.md). Its battery level appears on the sensor's card in the portal.

## Papouch TMU

A [USB thermometer](https://en.papouch.com/tmu-usb-thermometer-p4604/) (−55 to +125 °C) that sends its temperature as a text frame over a USB serial port (FTDI FT232EX), about every 10 seconds. It is read by [usb-serial](../collectors/usb-serial/README.md), which also describes its frame format.

## Other Tuya devices

- **Battery-powered Wi-Fi thermometers** (no station) report only to the Tuya cloud and keep no local connection, so only [tuya-cloud](../collectors/tuya-cloud/README.md) can read them.
- **Other Tuya gateways** (e.g. Zigbee) should work with [tuya-local](../collectors/tuya-local/README.md) when their data points are set in its configuration; this has not been tested yet.
