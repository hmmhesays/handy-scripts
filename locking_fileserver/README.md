# lockserve.sh

A small HTTP/1.1 file server on socat. For every request it takes a file lock
from the `x-lock-file` header, then serves the requested file while it holds
the lock.

## Start it

```
chmod +x lockserve.sh
./lockserve.sh
```

The server listens on port 8080 and serves files from `./public`. It creates
that folder and `./locks` if they do not exist. Stop it with Ctrl+C.

The script runs with any POSIX shell: `sh`, `dash`, `ash` or `bash`. It needs
these commands: `socat`, `flock`, `cat`, `date`, `mkdir`, `sleep`, `stat`,
`tr`, `sed`, `wc` and `realpath`. The script checks them at start and exits
with a list of the missing ones. `flock` can be the util-linux one or the
busybox one.

## Run it as a service

`lockserve.service` is a systemd unit. It runs the script as the user
`lockserve`, serves `/srv/lockserve/public` and keeps the locks in
`/var/lib/lockserve/locks`. Install it like this:

```
sudo useradd --system --no-create-home --shell /usr/sbin/nologin lockserve
sudo mkdir -p /opt/lockserve /srv/lockserve/public
sudo cp lockserve.sh README.md /opt/lockserve/
sudo chmod 0755 /opt/lockserve/lockserve.sh
sudo cp lockserve.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now lockserve
```

Change the paths or the settings in the unit file, then run
`sudo systemctl daemon-reload && sudo systemctl restart lockserve`.
See the log with `sudo journalctl -u lockserve -f`.

## Settings

Set these as environment variables:

| Setting | Default | Meaning |
| --- | --- | --- |
| `PORT` | `8080` | TCP port to listen on |
| `DOCROOT` | `./public` | directory to serve files from |
| `LOCK_DIR` | `./locks` | directory for the lock files |
| `LOCK_TIMEOUT` | `10` | seconds to wait for the lock; `0` fails at once |
| `HEAD_TIMEOUT` | `10` | seconds to wait for the request headers |

Example:

```
PORT=9000 DOCROOT=./site LOCK_DIR=./locks LOCK_TIMEOUT=5 ./lockserve.sh
```

Run `./lockserve.sh --help` to print the settings.

`LOCK_TIMEOUT` takes whole seconds. `HEAD_TIMEOUT` uses `read -t`, which
`bash` and busybox `ash` have. A shell whose `read` has no `-t` (for example
`dash`) waits for the request headers with no time limit.

## The x-lock-file header

Send this header to take a lock:

```
x-lock-file: <name>
```

The server takes an exclusive lock on `LOCK_DIR/<name>` before it reads the
file. Another request with the same name waits for the first one to finish.
Requests with different names do not block each other.

The name may contain only letters, digits, dot, dash and underscore, and it
must start with a letter or a digit. So the header cannot point outside
`LOCK_DIR`.

A request without the header is served at once, without a lock. If the header
is there but the name is not valid, the server answers `400`.

## Example

```
curl -H 'x-lock-file: report-42' http://localhost:8080/report.txt
```

Without the header the server sends the file and takes no lock:

```
curl http://localhost:8080/report.txt
```

Two clients can use the same lock. The second one waits, then reads the file
after the first one is done:

```
curl -H 'x-lock-file: report-42' http://localhost:8080/report.txt &
curl -H 'x-lock-file: report-42' http://localhost:8080/report.txt
```

## Answers

| Status | Meaning |
| --- | --- |
| `200` | file sent |
| `400` | bad lock name, or bad request target |
| `403` | directory, unreadable file, or path outside `DOCROOT` |
| `404` | file does not exist |
| `405` | method is not `GET` or `HEAD` |
| `503` | the lock is busy and `LOCK_TIMEOUT` ran out |

## Limits

- `GET` and `HEAD` only. No upload, no directory list, no range requests.
- The size is read once, before the body, so the answer is wrong if another
  program changes the file while the lock is held. Writers must take the same
  lock.
- The lock is a `flock` lock. It works between programs on one machine.
