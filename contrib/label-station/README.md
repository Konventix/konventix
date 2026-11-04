# Konventix label station (Raspberry Pi + Dymo LabelWriter 550)

A small Python script that prints visitor badges at the entrance. It polls
Konventix for print jobs, downloads each label as a PNG, prints it through CUPS
and reports the result. Konventix never connects to the Pi, so it works behind
the venue's NAT. Python 3 standard library only; no pip installs.

Target setup: Raspberry Pi OS Lite (Bookworm, Python 3.11), Dymo LabelWriter
550, Dymo 99014 labels (101 x 54 mm).

## How the flow works

1. The first check-in of a visitor at a checkpoint that belongs to this station
   creates one print job. Re-entry creates none.
2. The script fetches pending jobs (a long poll, so labels appear within a
   second or two), prints them and acknowledges each one. A failed print is
   reported as failed and shows up in the console.
3. Reprints are started from the console; they create a new job.
4. A job that is fetched but not acknowledged within 60 seconds is delivered
   again (for example after a crash), so a duplicate label is possible. Jobs
   older than 30 minutes expire and are skipped.

## Hardware notes

- The LabelWriter 550 only accepts genuine Dymo labels (the roll carries a
  chip). Third-party rolls are rejected by the printer. Use Dymo 99014.
- Debian's `printer-driver-dymo` (version 1.4.0.5) does NOT support the 550
  series. It covers the older 450 and 4xx models only. Do not use it.

## 1. Flash Raspberry Pi OS Lite

Use Raspberry Pi Imager, choose "Raspberry Pi OS Lite (64-bit)" (Bookworm), and
in the settings set hostname, user (examples below use `pi`), Wi-Fi or
Ethernet, and enable SSH. Boot, then:

```
sudo apt update && sudo apt full-upgrade -y
```

## 2. Install CUPS

```
sudo apt install -y cups
sudo usermod -aG lpadmin $USER      # log out and in again afterwards
```

## 3. Install the Dymo LabelWriter 550 driver (build from source)

Source: the official Dymo repository
<https://github.com/dymosoftware/Drivers>, directory `LW5xx_Linux`. It contains
the CUPS PPDs for the 550 series (`ppd/lw550.ppd`, `lw550t.ppd`, ...) and the
raster filter (`raster2dymolw_v2`, named in the PPD).

Build (verified against the repository's `INSTALL` file and a Nov 2024 Slackware
build report; NOT verified on a Raspberry Pi OS ARM machine, so treat the
Debian package names as "unverified"):

```
sudo apt install -y build-essential git autoconf automake libtool pkg-config \
     libcups2-dev libcupsimage2-dev
git clone https://github.com/dymosoftware/Drivers.git
cd Drivers/LW5xx_Linux
./configure
make
sudo make install
sudo systemctl restart cups
```

Known stumbling blocks (from the Slackware report; unverified on Pi OS):

- If `make` stops in `src/lm/LabelManagerLanguageMonitorV2.cpp` with a missing
  `time` symbol, add `#include <ctime>` below `#include <unistd.h>` in that
  file and run `make` again.
- If `configure` or `make` complains about `aclocal-1.15`, regenerate the build
  files first: `autoreconf -if`, then `./configure && make`.
- `./configure` installs to `/usr/share/cups` and `/usr/lib/cups` by default
  (per `INSTALL`). Check that the filter landed:
  `ls /usr/lib/cups/filter | grep -i dymo`.

The PPD should now be listed: `lpinfo -m | grep -i 550`.

## 4. Add the printer queue

Connect the printer by USB and switch it on.

```
lpinfo -v | grep -i dymo
# e.g. usb://DYMO/LabelWriter%20550?serial=XXXXXXXX
lpinfo -m | grep -i 550          # copy the model id of the LabelWriter 550
sudo lpadmin -p dymo550 -E -v "usb://DYMO/LabelWriter%20550?serial=XXXXXXXX" -m <model id>
lpstat -p dymo550                # should say: idle, enabled
```

The model id is whatever `lpinfo -m` prints for the 550 PPD (unverified: likely
a path ending in `lw550.ppd`). Use a plain name such as `dymo550`; it goes into
`PRINTER`.

## 5. Find the PageSize name for 99014

```
lpoptions -p dymo550 -l | grep -i pagesize
```

In the official `lw550.ppd` two entries share code 99014 (both 154 x 286 pt,
about 54 x 101 mm): `w154h286.1` ("Name Badge Label") and `w154h286.2`
("Shipping"). Either works; the default `MEDIA=w154h286.1` is what
`label-station.env.example` uses. If your listing differs, use the name
that is shown next to 99014 and note it down for `MEDIA`.

## 6. Test the printer without Konventix

Download any PNG of the right shape (a Konventix test label, or a 638 x 1193
portrait image), then:

```
sudo mkdir -p /opt/konventix-label-station
sudo cp konventix_label_station.py /opt/konventix-label-station/
python3 /opt/konventix-label-station/konventix_label_station.py \
    --print-file test.png --printer dymo550 --media w154h286.1
```

A label should come out. If not, see Troubleshooting.

## 7. Enrol the station in the Konventix console

In the console, open the event, then the entrance area, then the label
stations page (the menu path may differ slightly by version: look for
"Label stations" / "Etikettenstationen" under the entrance section). Add a
station, give it a name, assign the checkpoints it serves, and copy the token
that is shown. The token is displayed once.

## 8. Configure and check

```
sudo useradd --system --home-dir /nonexistent --shell /usr/sbin/nologin -g lp konventix-label
sudo cp label-station.env.example /etc/konventix-label-station.env
sudo nano /etc/konventix-label-station.env      # URL, token, PRINTER, MEDIA
sudo chown root:konventix-label /etc/konventix-label-station.env
sudo chmod 640 /etc/konventix-label-station.env

sudo -u konventix-label python3 /opt/konventix-label-station/konventix_label_station.py --check
```

`--check` prints the station name, event and rotation from the server and
verifies that `lp` and the queue exist. Then click "Print test label" in the
console and run:

```
sudo -u konventix-label python3 /opt/konventix-label-station/konventix_label_station.py --once
```

The label comes out and the console shows the job as printed. To test without a
printer use `--dry-run /tmp/labels` (saves PNG and JSON, then acknowledges;
add `--no-ack` to leave the jobs pending). The JSON contains personal data.

## 9. Run it as a service

```
sudo cp konventix-label-station.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now konventix-label-station
journalctl -u konventix-label-station -f
```

The unit runs as `konventix-label` in group `lp`, restarts always and waits for
`network-online.target`. One log line per job: job id, kind, result. No visitor
data is logged.

## Configuration

Set in `/etc/konventix-label-station.env` (see the example file); flags
override the file. `--config FILE` selects another file.

| Key | Meaning |
|---|---|
| `KONVENTIX_URL`, `STATION_TOKEN` | server and station token |
| `PRINTER`, `MEDIA` | CUPS queue and PageSize (`-o media=`) |
| `LP_OPTIONS` | extra `-o` options, space separated |
| `ROTATE` | `0` or `90`; empty uses the station's console setting |
| `POLL_SECONDS` | empty = server value, else 2 |
| `WAIT_SECONDS` | long-poll hold, default 20 |
| `CONFIRM_CUPS` | `1` = wait until CUPS finished the job before acknowledging |
| `CONFIRM_TIMEOUT` | seconds to wait for CUPS (default 90) |

Modes: `--check`, `--once`, `--dry-run DIR`, `--print-file FILE`; default is the
endless loop.

## Troubleshooting

- **Blank label:** wrong rotation or media. The 550 takes the label in feed
  orientation (the 54 mm edge across the head), so `ROTATE=90` (or the console
  setting 90) with `MEDIA=w154h286.1`. Try `ROTATE=0` if the printer prints
  rotated or empty. Check `lpoptions -p dymo550 -l` that the PageSize matches
  the label in the printer, and that the label is a genuine Dymo roll.
- **Cut off or scaled:** add `LP_OPTIONS=fit-to-page`, or if the print is
  shrunk, `LP_OPTIONS=scaling=100`. Try them one at a time and compare. Also
  check `DymoPrintQuality` (Barcodes and Graphics is better for QR codes):
  `LP_OPTIONS=DymoPrintQuality=Graphics` (use the value name shown by
  `lpoptions -l`).
- **QR hard to scan:** `LP_OPTIONS=DymoPrintDensity=Dark`.
- **401 in the log:** token revoked or wrong. Check `STATION_TOKEN`, or enrol a
  new token in the console. The script keeps retrying every minute.
- **410 / "label gone":** the job expired (older than 30 minutes); it is
  skipped. Reprint from the console.
- **Queue paused / nothing prints:** `lpstat -p dymo550`; resume with
  `sudo cupsenable dymo550` (and `sudo cupsaccept dymo550`). With
  `CONFIRM_CUPS=1` a stopped queue reports the job as failed.
- **Printer not found over USB:** `lpinfo -v`; replug; check
  `lsusb | grep -i dymo`.

## Data protection

The Pi receives personal data (name, username, seat, social handles) for every
label. Keep the token secret (file mode 640), do not copy the Pi's disk or logs
around, and use a Pi that is physically supervised. The script writes only job
ids and results to the log, and stores no labels (the PNG is a temp file that
is deleted right after printing). If a device is lost or stolen, revoke the
station's token in the console immediately; it stops receiving jobs at once.

## Tests

```
python3 -m unittest discover -s contrib/label-station/tests
```

Uses an in-process fake server and shell shims for `lp`/`lpstat`.
