#!/bin/sh
#
# lockserve.sh - a small HTTP/1.1 file server on socat that takes a file lock
#                from the "x-lock-file" request header before it serves a file.
#
# For every request the script:
#   1. reads the request line and the request headers,
#   2. takes the optional lock name from the "x-lock-file" header
#      (case-insensitive),
#   3. takes an exclusive flock(2) lock on "$LOCK_DIR/<lock name>",
#   4. serves the requested file below $DOCROOT while it holds the lock,
#   5. releases the lock when the handler process exits.
#
# A request without the header is served at once, without a lock.
#
# Usage:
#   ./lockserve.sh                          start on port 8080
#   PORT=9000 DOCROOT=./site ./lockserve.sh
#
#   curl -H 'x-lock-file: report-42' http://localhost:8080/report.txt
#
# Settings (environment variables):
#   PORT           TCP port to listen on            (default 8080)
#   DOCROOT        directory to serve files from    (default ./public)
#   LOCK_DIR       directory for the lock files     (default ./locks)
#   LOCK_TIMEOUT   seconds to wait for the lock     (default 10; 0 = fail at once)
#   HEAD_TIMEOUT   seconds to wait for the headers  (default 10)
#
# Needs: a POSIX shell (sh, dash, ash or bash) and these commands:
#   socat, flock, cat, date, mkdir, sleep, stat, tr, sed, wc, realpath
# The script checks them at start.
#
# HEAD_TIMEOUT uses "read -t", which bash and busybox ash have. A shell whose
# read has no -t (for example dash) waits for the request headers with no time
# limit.
#
# The lock name may contain only letters, digits, dot, dash and underscore,
# so it cannot leave $LOCK_DIR.

set -u

PORT=${PORT:-8080}
DOCROOT=${DOCROOT:-./public}
LOCK_DIR=${LOCK_DIR:-./locks}
LOCK_TIMEOUT=${LOCK_TIMEOUT:-10}
HEAD_TIMEOUT=${HEAD_TIMEOUT:-10}

LOCKED=0
CR=$(printf '\r')

# Does this shell's read support -t (a timeout)?
READ_TIMEOUT=0
if printf 'x\n' | { read -r -t 1 _probe; } 2>/dev/null; then
  READ_TIMEOUT=1
fi

log() {
  printf '[%s] %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*" >&2
}

die() {
  log "error: $*"
  exit 1
}

usage() {
  cat <<'EOF'
lockserve.sh - serve files on socat, one lock per request

  ./lockserve.sh              start the server
  ./lockserve.sh --help       show this text

Settings (environment variables):
  PORT            port to listen on              (default 8080)
  DOCROOT         directory to serve files from  (default ./public)
  LOCK_DIR        directory for the lock files   (default ./locks)
  LOCK_TIMEOUT    seconds to wait for the lock   (default 10)
  HEAD_TIMEOUT    seconds to wait for headers    (default 10)

Send this header to take a lock:
  x-lock-file: <name>

The server takes an exclusive lock on LOCK_DIR/<name>, then serves the file.
A request without the header is served at once, without a lock.
Example:
  curl -H 'x-lock-file: report-42' http://localhost:8080/report.txt
EOF
}

# Read the request line (split on blanks).
read_request() {
  if [ "$READ_TIMEOUT" = 1 ]; then
    read -r -t "$HEAD_TIMEOUT" "$@"
  else
    read -r "$@"
  fi
}

# Read one header line, with no field splitting.
read_header_line() {
  if [ "$READ_TIMEOUT" = 1 ]; then
    IFS= read -r -t "$HEAD_TIMEOUT" "$@"
  else
    IFS= read -r "$@"
  fi
}

# Print the byte size of a file (GNU stat, then BSD stat, then wc).
file_size() {
  local size=
  size=$(stat -c %s "$1" 2>/dev/null) || size=
  if [ -z "$size" ]; then
    size=$(stat -f %s "$1" 2>/dev/null) || size=
  fi
  if [ -z "$size" ]; then
    size=$(wc -c < "$1" 2>/dev/null | tr -d ' ') || size=
  fi
  printf '%s' "$size"
}

# Print a Content-Type for the file name.
mime_type() {
  local ext=${1##*.}
  ext=$(printf '%s' "$ext" | tr 'A-Z' 'a-z')
  case $ext in
    html | htm) printf 'text/html; charset=utf-8' ;;
    txt | md | log | sh | ini | conf) printf 'text/plain; charset=utf-8' ;;
    css) printf 'text/css; charset=utf-8' ;;
    js) printf 'application/javascript' ;;
    json) printf 'application/json' ;;
    xml) printf 'application/xml' ;;
    csv) printf 'text/csv; charset=utf-8' ;;
    pdf) printf 'application/pdf' ;;
    png) printf 'image/png' ;;
    jpg | jpeg) printf 'image/jpeg' ;;
    gif) printf 'image/gif' ;;
    svg) printf 'image/svg+xml' ;;
    webp) printf 'image/webp' ;;
    ico) printf 'image/x-icon' ;;
    zip) printf 'application/zip' ;;
    gz) printf 'application/gzip' ;;
    *) printf 'application/octet-stream' ;;
  esac
}

# Decode %XX escapes. Return 1 on a bad escape.
url_decode() {
  local rest=$1 out= ch hex val oct
  while [ -n "$rest" ]; do
    ch=${rest%"${rest#?}"}
    case $ch in
      '%')
        hex=${rest#%}
        hex=${hex%"${hex#??}"}
        case $hex in
          [0-9A-Fa-f][0-9A-Fa-f])
            val=$((0x$hex))
            oct=$(printf '%03o' "$val")
            out=$out$(printf "\\$oct")
            rest=${rest#???}
            ;;
          *) return 1 ;;
        esac
        ;;
      '+')
        out=$out' '
        rest=${rest#?}
        ;;
      *)
        out=$out$ch
        rest=${rest#?}
        ;;
    esac
  done
  printf '%s' "$out"
}

# Send a short error answer.
send_error() {
  local code=$1 reason=$2 msg=$3
  local body
  body=$msg'
'
  {
    printf 'HTTP/1.1 %s %s\r\n' "$code" "$reason"
    printf 'Date: %s\r\n' "$(date -u '+%a, %d %b %Y %H:%M:%S GMT')"
    printf 'Content-Type: text/plain; charset=utf-8\r\n'
    printf 'Content-Length: %s\r\n' "${#body}"
    printf 'Connection: close\r\n'
    printf '\r\n'
    printf '%s' "$body"
  } >&1
}

# Send one file. The caller holds the lock, if any.
send_file() {
  local file=$1 method=$2
  local size type
  size=$(file_size "$file")
  type=$(mime_type "$file")
  {
    printf 'HTTP/1.1 200 OK\r\n'
    printf 'Date: %s\r\n' "$(date -u '+%a, %d %b %Y %H:%M:%S GMT')"
    printf 'Content-Type: %s\r\n' "$type"
    printf 'Content-Length: %s\r\n' "$size"
    printf 'Connection: close\r\n'
    printf '\r\n'
  } >&1
  if [ "$method" != HEAD ]; then
    cat "$file" >&1
  fi
}

# Take the exclusive lock on fd 9. Wait up to LOCK_TIMEOUT whole seconds.
# A busy lock retries every 0.1s. This uses only "flock -x -n", which
# util-linux flock and busybox flock both have (busybox flock has no -w).
# Return 0 = locked, 1 = cannot open, 2 = timeout.
acquire_lock() {
  local name=$1 tries=
  LOCKED=0
  : >>"$LOCK_DIR/$name" 2>/dev/null || return 1
  exec 9>>"$LOCK_DIR/$name" || return 1
  tries=$((LOCK_TIMEOUT * 10))
  if [ "$tries" -lt 0 ]; then
    tries=0
  fi
  while :; do
    if flock -x -n 9; then
      LOCKED=1
      return 0
    fi
    if [ "$tries" -le 0 ]; then
      break
    fi
    tries=$((tries - 1))
    sleep 0.1
  done
  exec 9>&-
  return 2
}

release_lock() {
  if [ "$LOCKED" = 1 ]; then
    flock -u 9 2>/dev/null
    exec 9>&-
    LOCKED=0
  fi
}

# One request. socat gives us the client socket as stdin and stdout.
handle() {
  local peer=${SOCAT_PEERADDR:-unknown}
  local method= target= proto= name= line= lower=
  local path= file= real= state= i=0

  if ! read_request method target proto; then
    log "$peer: no request from client"
    return 0
  fi
  method=${method%"$CR"}
  target=${target%"$CR"}

  # Read the headers until the empty line. Look for x-lock-file.
  name=
  while [ "$i" -lt 100 ]; do
    i=$((i + 1))
    if ! read_header_line line; then
      break
    fi
    line=${line%"$CR"}
    [ -z "$line" ] && break
    lower=$(printf '%s' "$line" | tr 'A-Z' 'a-z')
    case $lower in
      x-lock-file:*)
        name=${line#*:}
        name=${name#"${name%%[![:space:]]*}"}
        name=${name%"${name##*[![:space:]]}"}
        ;;
    esac
  done

  case $method in
    GET | HEAD) ;;
    *)
      log "$peer: $method $target -> 405"
      send_error 405 "Method Not Allowed" "Only GET and HEAD are supported."
      return 0
      ;;
  esac

  # No header: serve the file at once, without a lock.
  if [ -z "$name" ]; then
    log "$peer: $method $target no x-lock-file header, no lock"
  else
    case $name in
      *[!A-Za-z0-9._-]* | [!A-Za-z0-9]*)
        log "$peer: $method $target -> 400 (bad lock name)"
        send_error 400 "Bad Request" "The x-lock-file value is not a valid lock name."
        return 0
        ;;
    esac

    acquire_lock "$name"
    state=$?
    case $state in
      0)
        log "$peer: $method $target lock=$name acquired"
        ;;
      2)
        log "$peer: $method $target lock=$name busy (timeout ${LOCK_TIMEOUT}s)"
        send_error 503 "Service Unavailable" "The lock is busy. Try again later."
        return 0
        ;;
      *)
        log "$peer: $method $target lock=$name error (cannot open lock file)"
        send_error 500 "Internal Server Error" "Cannot open the lock file."
        return 0
        ;;
    esac
  fi

  # Serve inside the lock.
  target=${target%%\?*}
  if [ "${target#/}" = "$target" ]; then
    log "$peer: $method $target -> 400 (bad request target)"
    send_error 400 "Bad Request" "The request target must start with '/'."
  elif ! path=$(url_decode "$target"); then
    log "$peer: $method $target -> 400 (bad escape)"
    send_error 400 "Bad Request" "The request target has a bad escape."
  else
    case "/$path/" in
      */../*)
        log "$peer: $method $path -> 400 (path traversal)"
        send_error 400 "Bad Request" "The request target is not allowed."
        path=
        ;;
    esac
    if [ -n "$path" ]; then
      file="$DOCROOT$path"
      if [ -d "$file" ]; then
        log "$peer: $method $path -> 403 (directory)"
        send_error 403 "Forbidden" "Directory requests are not supported."
      elif [ ! -e "$file" ]; then
        log "$peer: $method $path -> 404"
        send_error 404 "Not Found" "The file does not exist."
      elif [ ! -r "$file" ]; then
        log "$peer: $method $path -> 403 (not readable)"
        send_error 403 "Forbidden" "The file is not readable."
      else
        real=
        real=$(realpath "$file" 2>/dev/null) || real=
        if [ -n "$real" ]; then
          case $real in
            "$DOCROOT"/*) file=$real ;;
            *)
              log "$peer: $method $path -> 403 (outside docroot)"
              send_error 403 "Forbidden" "The file is outside the document root."
              file=
              ;;
          esac
        fi
        if [ -n "$file" ]; then
          send_file "$file" "$method"
          log "$peer: $method $path lock=${name:-none} -> 200"
        fi
      fi
    fi
  fi

  release_lock
  exec 1>&- 0<&-
  return 0
}

# Every external command the script calls. Stop at start if one is missing.
check_deps() {
  local cmd missing=
  for cmd in socat flock cat date mkdir sleep stat tr sed wc realpath; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
      missing="$missing $cmd"
    fi
  done
  if [ -n "$missing" ]; then
    log "missing command(s):$missing"
    log "need socat, flock (util-linux or busybox), and cat date mkdir sleep stat tr sed wc realpath"
    exit 1
  fi
}

main() {
  case ${1:-} in
    -h | --help)
      usage
      exit 0
      ;;
  esac

  check_deps

  mkdir -p "$DOCROOT" || die "cannot create DOCROOT $DOCROOT"
  mkdir -p "$LOCK_DIR" || die "cannot create LOCK_DIR $LOCK_DIR"
  DOCROOT=$(CDPATH= cd "$DOCROOT" && pwd) || die "cannot enter DOCROOT"
  LOCK_DIR=$(CDPATH= cd "$LOCK_DIR" && pwd) || die "cannot enter LOCK_DIR"

  local self_dir= self= exec_path=
  case $0 in
    */*) self_dir=${0%/*} ;;
    *) self_dir=. ;;
  esac
  [ -z "$self_dir" ] && self_dir=/
  self=$(CDPATH= cd "$self_dir" && pwd)/${0##*/}
  # socat needs commas in the EXEC path escaped.
  exec_path=$(printf '%s' "$self" | sed 's/,/\\,/g')

  # socat starts the handler as a new process: pass the settings on.
  export DOCROOT LOCK_DIR LOCK_TIMEOUT HEAD_TIMEOUT PORT
  export LOCKSERVE_HANDLER=1
  log "listening on port $PORT (docroot $DOCROOT, lock dir $LOCK_DIR)"
  exec socat "TCP-LISTEN:${PORT},reuseaddr,fork" "EXEC:${exec_path}"
}

if [ "${LOCKSERVE_HANDLER:-0}" = 1 ]; then
  handle
  exit 0
fi

main "$@"
