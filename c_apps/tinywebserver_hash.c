/*
 * Tiny static-file HTTP/1.0 server.
 *
 * Usage:   ./server <host> <port> <document_root>
 *
 * Hashes:  send "Accept: md5" or "Accept: sha256" to get the file's
 *          lowercase hex digest (plus "\n") instead of its contents:
 *            curl -H 'Accept: sha256' http://127.0.0.1:8080/file.txt
 *
 * Build (no dependencies beyond libc + pthreads):
 *   cc -std=c99 -O2 -pthread server.c -o server
 *
 * Static binary (Linux, glibc) -- safe here: no NSS/getaddrinfo used:
 *   cc -std=c99 -O2 -static -pthread server.c -o server
 *   strip server                      # optional, shrinks the binary
 *
 * Static binary (Linux, musl -- smaller; apt install musl-tools):
 *   musl-gcc -std=c99 -O2 -static -pthread server.c -o server
 *
 * Cross-compile example (ARM64):
 *   aarch64-linux-gnu-gcc -std=c99 -O2 -static -pthread server.c -o server
 *
 * Notes:
 *   - FreeBSD/OpenBSD/NetBSD: same commands, -static works.
 *   - macOS: fully static binaries aren't supported; use the plain
 *     build (it only links libSystem, present on every Mac).
 *   - Log timestamps use /etc/localtime; without it they're UTC.
 */

/* glibc hides flock()/dprintf()/strdup() under -std=c99 without this;
 * harmless on macOS and the BSDs, which expose them by default. */
#define _DEFAULT_SOURCE

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <stdarg.h>
#include <errno.h>
#include <strings.h>
#include <stdint.h>
#include <signal.h>
#include <unistd.h>
#include <fcntl.h>
#include <pthread.h>
#include <arpa/inet.h>
#include <netinet/in.h>
#include <sys/stat.h>
#include <sys/file.h>
#include <sys/socket.h>
#include <time.h>


#define BUF_SIZE 4096

typedef struct {
    int client_fd;
    char docroot[1024];
} client_args;

/* All logging goes through log_msg(): the lock covers formatting the
 * timestamp and printing the line, so concurrent threads can't garble
 * each other's output. Each line is flushed immediately. */
static pthread_mutex_t log_lock = PTHREAD_MUTEX_INITIALIZER;

static void log_msg(FILE *out, const char *fmt, ...) {
    char ts[32];
    struct tm tm_info;
    time_t now = time(NULL);
    localtime_r(&now, &tm_info);
    strftime(ts, sizeof(ts), "%Y-%m-%d %H:%M:%S", &tm_info);

    va_list ap;
    va_start(ap, fmt);
    pthread_mutex_lock(&log_lock);
    fprintf(out, "[%s] ", ts);
    vfprintf(out, fmt, ap);
    fflush(out);
    pthread_mutex_unlock(&log_lock);
    va_end(ap);
}

void join_path(char *dest, const char *docroot, const char *url_path, size_t maxlen) {
    if (docroot[strlen(docroot) - 1] == '/')
        snprintf(dest, maxlen, "%s%s", docroot, url_path[0] == '/' ? url_path + 1 : url_path);
    else
        snprintf(dest, maxlen, "%s/%s", docroot, url_path[0] == '/' ? url_path + 1 : url_path);
}

/* Looks up the MIME type by the file's extension (the text after the
 * last '.' in the final path component), case-insensitively. */
const char *get_mime_type(const char *path) {
    static const char *types[][2] = {
        { "html", "text/html" },      { "htm",  "text/html" },
        { "css",  "text/css" },       { "js",   "application/javascript" },
        { "json", "application/json" },
        { "jpg",  "image/jpeg" },     { "jpeg", "image/jpeg" },
        { "png",  "image/png" },      { "gif",  "image/gif" },
        { "svg",  "image/svg+xml" },  { "txt",  "text/plain" },
    };
    const char *slash = strrchr(path, '/');
    const char *dot = strrchr(slash ? slash : path, '.');
    if (dot) {
        for (size_t i = 0; i < sizeof(types) / sizeof(types[0]); i++)
            if (strcasecmp(dot + 1, types[i][0]) == 0) return types[i][1];
    }
    return "application/octet-stream";
}

/* ------------------------------------------------------------------ */
/* MD5 (RFC 1321) and SHA-256 (FIPS 180-4).                            */
/* Both use 64-byte blocks and a 64-bit bit-length trailer, so they    */
/* share one context and one update/final routine. All loads/stores    */
/* are done byte by byte, so results don't depend on CPU endianness.   */
/* ------------------------------------------------------------------ */

enum hash_algo { HASH_NONE = 0, HASH_MD5, HASH_SHA256 };

typedef struct {
    enum hash_algo algo;
    uint32_t h[8];
    uint64_t total;     /* bytes hashed so far */
    uint8_t  buf[64];
    size_t   used;      /* bytes waiting in buf */
} hash_ctx;

#define ROTL(x, n) (((x) << (n)) | ((x) >> (32 - (n))))
#define ROTR(x, n) (((x) >> (n)) | ((x) << (32 - (n))))

static const uint32_t md5_k[64] = {
    0xd76aa478, 0xe8c7b756, 0x242070db, 0xc1bdceee, 0xf57c0faf, 0x4787c62a, 0xa8304613, 0xfd469501,
    0x698098d8, 0x8b44f7af, 0xffff5bb1, 0x895cd7be, 0x6b901122, 0xfd987193, 0xa679438e, 0x49b40821,
    0xf61e2562, 0xc040b340, 0x265e5a51, 0xe9b6c7aa, 0xd62f105d, 0x02441453, 0xd8a1e681, 0xe7d3fbc8,
    0x21e1cde6, 0xc33707d6, 0xf4d50d87, 0x455a14ed, 0xa9e3e905, 0xfcefa3f8, 0x676f02d9, 0x8d2a4c8a,
    0xfffa3942, 0x8771f681, 0x6d9d6122, 0xfde5380c, 0xa4beea44, 0x4bdecfa9, 0xf6bb4b60, 0xbebfbc70,
    0x289b7ec6, 0xeaa127fa, 0xd4ef3085, 0x04881d05, 0xd9d4d039, 0xe6db99e5, 0x1fa27cf8, 0xc4ac5665,
    0xf4292244, 0x432aff97, 0xab9423a7, 0xfc93a039, 0x655b59c3, 0x8f0ccc92, 0xffeff47d, 0x85845dd1,
    0x6fa87e4f, 0xfe2ce6e0, 0xa3014314, 0x4e0811a1, 0xf7537e82, 0xbd3af235, 0x2ad7d2bb, 0xeb86d391
};

static const uint8_t md5_s[64] = {
    7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22,
    5,  9, 14, 20, 5,  9, 14, 20, 5,  9, 14, 20, 5,  9, 14, 20,
    4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23,
    6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21
};

static void md5_block(uint32_t h[8], const uint8_t *p) {
    uint32_t m[16];
    for (int i = 0; i < 16; i++)
        m[i] = (uint32_t)p[i * 4] | ((uint32_t)p[i * 4 + 1] << 8) |
               ((uint32_t)p[i * 4 + 2] << 16) | ((uint32_t)p[i * 4 + 3] << 24);

    uint32_t a = h[0], b = h[1], c = h[2], d = h[3];
    for (int i = 0; i < 64; i++) {
        uint32_t f;
        int g;
        if (i < 16)      { f = (b & c) | (~b & d); g = i; }
        else if (i < 32) { f = (d & b) | (~d & c); g = (5 * i + 1) % 16; }
        else if (i < 48) { f = b ^ c ^ d;          g = (3 * i + 5) % 16; }
        else             { f = c ^ (b | ~d);       g = (7 * i) % 16; }
        f += a + md5_k[i] + m[g];
        a = d; d = c; c = b;
        b += ROTL(f, md5_s[i]);
    }
    h[0] += a; h[1] += b; h[2] += c; h[3] += d;
}

static const uint32_t sha256_k[64] = {
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
};

static void sha256_block(uint32_t h[8], const uint8_t *p) {
    uint32_t w[64];
    for (int i = 0; i < 16; i++)
        w[i] = ((uint32_t)p[i * 4] << 24) | ((uint32_t)p[i * 4 + 1] << 16) |
               ((uint32_t)p[i * 4 + 2] << 8) | (uint32_t)p[i * 4 + 3];
    for (int i = 16; i < 64; i++) {
        uint32_t s0 = ROTR(w[i - 15], 7) ^ ROTR(w[i - 15], 18) ^ (w[i - 15] >> 3);
        uint32_t s1 = ROTR(w[i - 2], 17) ^ ROTR(w[i - 2], 19) ^ (w[i - 2] >> 10);
        w[i] = w[i - 16] + s0 + w[i - 7] + s1;
    }

    uint32_t a = h[0], b = h[1], c = h[2], d = h[3];
    uint32_t e = h[4], f = h[5], g = h[6], hh = h[7];
    for (int i = 0; i < 64; i++) {
        uint32_t S1 = ROTR(e, 6) ^ ROTR(e, 11) ^ ROTR(e, 25);
        uint32_t ch = (e & f) ^ (~e & g);
        uint32_t t1 = hh + S1 + ch + sha256_k[i] + w[i];
        uint32_t S0 = ROTR(a, 2) ^ ROTR(a, 13) ^ ROTR(a, 22);
        uint32_t mj = (a & b) ^ (a & c) ^ (b & c);
        uint32_t t2 = S0 + mj;
        hh = g; g = f; f = e; e = d + t1;
        d = c; c = b; b = a; a = t1 + t2;
    }
    h[0] += a; h[1] += b; h[2] += c; h[3] += d;
    h[4] += e; h[5] += f; h[6] += g; h[7] += hh;
}

static void hash_block(hash_ctx *ctx, const uint8_t *p) {
    if (ctx->algo == HASH_MD5) md5_block(ctx->h, p);
    else                       sha256_block(ctx->h, p);
}

static void hash_init(hash_ctx *ctx, enum hash_algo algo) {
    static const uint32_t md5_iv[4] = {
        0x67452301, 0xefcdab89, 0x98badcfe, 0x10325476
    };
    static const uint32_t sha256_iv[8] = {
        0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
        0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19
    };
    memset(ctx, 0, sizeof(*ctx));
    ctx->algo = algo;
    if (algo == HASH_MD5) memcpy(ctx->h, md5_iv, sizeof(md5_iv));
    else                  memcpy(ctx->h, sha256_iv, sizeof(sha256_iv));
}

static void hash_update(hash_ctx *ctx, const uint8_t *data, size_t len) {
    ctx->total += len;
    while (len > 0) {
        size_t take = 64 - ctx->used;
        if (take > len) take = len;
        memcpy(ctx->buf + ctx->used, data, take);
        ctx->used += take;
        data += take;
        len -= take;
        if (ctx->used == 64) {
            hash_block(ctx, ctx->buf);
            ctx->used = 0;
        }
    }
}

/* Writes the lowercase hex digest plus a trailing NUL into hex
 * (needs 33 bytes for MD5, 65 for SHA-256). Returns the hex length. */
static size_t hash_final_hex(hash_ctx *ctx, char *hex) {
    static const char digits[] = "0123456789abcdef";
    uint64_t bits = ctx->total * 8;

    ctx->buf[ctx->used++] = 0x80;
    if (ctx->used > 56) {
        memset(ctx->buf + ctx->used, 0, 64 - ctx->used);
        hash_block(ctx, ctx->buf);
        ctx->used = 0;
    }
    memset(ctx->buf + ctx->used, 0, 56 - ctx->used);
    for (int i = 0; i < 8; i++) {
        /* MD5 stores the length little-endian, SHA-256 big-endian */
        int shift = (ctx->algo == HASH_MD5) ? 8 * i : 8 * (7 - i);
        ctx->buf[56 + i] = (uint8_t)(bits >> shift);
    }
    hash_block(ctx, ctx->buf);

    int words = (ctx->algo == HASH_MD5) ? 4 : 8;
    size_t n = 0;
    for (int w = 0; w < words; w++) {
        for (int i = 0; i < 4; i++) {
            int shift = (ctx->algo == HASH_MD5) ? 8 * i : 8 * (3 - i);
            uint8_t byte = (uint8_t)(ctx->h[w] >> shift);
            hex[n++] = digits[byte >> 4];
            hex[n++] = digits[byte & 0x0f];
        }
    }
    hex[n] = '\0';
    return n;
}

/* ------------------------------------------------------------------ */
/* Accept header parsing                                               */
/* ------------------------------------------------------------------ */

/* Finds the Accept header in a raw request and returns the first
 * listed value that is "md5" or "sha256" (case-insensitive, ;params
 * ignored). Anything else, or no Accept header, returns HASH_NONE. */
static enum hash_algo requested_hash(const char *req) {
    const char *line = strstr(req, "\r\n");   /* skip the request line */
    while (line) {
        line += 2;
        const char *end = strstr(line, "\r\n");
        if (!end || end == line) break;        /* end of headers */

        if (strncasecmp(line, "Accept:", 7) == 0) {
            const char *p = line + 7;
            while (p < end) {
                while (p < end && (*p == ' ' || *p == '\t' || *p == ',')) p++;
                const char *tok = p;
                while (p < end && *p != ',' && *p != ';' && *p != ' ' && *p != '\t') p++;
                size_t len = (size_t)(p - tok);
                if (len == 3 && strncasecmp(tok, "md5", 3) == 0) return HASH_MD5;
                if (len == 6 && strncasecmp(tok, "sha256", 6) == 0) return HASH_SHA256;
                while (p < end && *p != ',') p++;  /* skip ;q=... etc. */
            }
        }
        line = end;
    }
    return HASH_NONE;
}

/* ------------------------------------------------------------------ */

/* Writes all len bytes, retrying after partial writes and EINTR.
 * Returns 0 on success, -1 if the write failed (e.g. client gone). */
static int write_all(int fd, const void *buf, size_t len) {
    const char *p = buf;
    while (len > 0) {
        ssize_t n = write(fd, p, len);
        if (n < 0) {
            if (errno == EINTR) continue;
            return -1;
        }
        p += n;
        len -= (size_t)n;
    }
    return 0;
}

/* Opens a regular file with a shared lock, or sends a 404 and
 * returns -1. Directories and other non-regular files count as 404. */
static int open_locked(int client_fd, const char *fullpath) {
    int fd = open(fullpath, O_RDONLY);
    struct stat st;
    if (fd != -1 && (fstat(fd, &st) == -1 || !S_ISREG(st.st_mode))) {
        close(fd);
        fd = -1;
    }
    if (fd == -1) {
        dprintf(client_fd, "HTTP/1.0 404 Not Found\r\nContent-Type: text/plain\r\n\r\nFile not found.\n");
        return -1;
    }

    // Apply a read lock (shared lock) to the file
    if (flock(fd, LOCK_SH) == -1) {
        dprintf(client_fd, "HTTP/1.0 500 Internal Server Error\r\nContent-Type: text/plain\r\n\r\nFailed to lock file.\n");
        close(fd);
        return -1;
    }
    return fd;
}

void serve_file(int client_fd, const char *fullpath) {
    int fd = open_locked(client_fd, fullpath);
    if (fd == -1) return;

    // Get the file size
    off_t file_size = lseek(fd, 0, SEEK_END);
    lseek(fd, 0, SEEK_SET);

    // Send the HTTP response header
    dprintf(client_fd, "HTTP/1.0 200 OK\r\n");
    dprintf(client_fd, "Content-Type: %s\r\n", get_mime_type(fullpath));
    dprintf(client_fd, "Content-Length: %lld\r\n", (long long)file_size);
    dprintf(client_fd, "\r\n");

    // Read the file and send its contents
    char buffer[BUF_SIZE];
    ssize_t bytes_read;
    while ((bytes_read = read(fd, buffer, sizeof(buffer))) > 0) {
        if (write_all(client_fd, buffer, (size_t)bytes_read) < 0) break;  // client gone
    }

    // Unlock the file after reading
    flock(fd, LOCK_UN);

    // Close the file descriptor
    close(fd);
}

/* Responds with the file's hex digest instead of its contents. */
void serve_hash(int client_fd, const char *fullpath, enum hash_algo algo) {
    int fd = open_locked(client_fd, fullpath);
    if (fd == -1) return;

    hash_ctx ctx;
    hash_init(&ctx, algo);

    uint8_t buffer[BUF_SIZE];
    ssize_t bytes_read;
    while ((bytes_read = read(fd, buffer, sizeof(buffer))) > 0)
        hash_update(&ctx, buffer, (size_t)bytes_read);

    flock(fd, LOCK_UN);
    close(fd);

    if (bytes_read < 0) {
        dprintf(client_fd, "HTTP/1.0 500 Internal Server Error\r\nContent-Type: text/plain\r\n\r\nRead error.\n");
        return;
    }

    char hex[65];
    size_t hex_len = hash_final_hex(&ctx, hex);

    log_msg(stdout, "[Response] 200 %s %s %s\n",
           algo == HASH_MD5 ? "md5" : "sha256", fullpath, hex);

    dprintf(client_fd,
        "HTTP/1.0 200 OK\r\nContent-Type: text/plain\r\nContent-Length: %lu\r\n\r\n%s\n",
        (unsigned long)(hex_len + 1), hex);
}

void *handle_client_thread(void *arg) {
    client_args *cargs = (client_args *)arg;
    int client_fd = cargs->client_fd;

    // Copy docroot to a new memory location to preserve it
    const char *docroot = strdup(cargs->docroot);

    // Free cargs structure after copying docroot
    free(cargs);

    if (docroot == NULL) {
        log_msg(stderr, "[Error] Failed to copy docroot.\n");
        close(client_fd);
        return NULL;
    }

    // Read until the end of the headers (or the buffer is full), since
    // a single read() can return only part of the request.
    char buf[BUF_SIZE];
    size_t len = 0;
    while (len < BUF_SIZE - 1) {
        ssize_t n = read(client_fd, buf + len, BUF_SIZE - 1 - len);
        if (n <= 0) break;
        len += (size_t)n;
        buf[len] = '\0';
        if (strstr(buf, "\r\n\r\n")) break;
    }
    if (len == 0) {
        free((void *)docroot); // Free docroot before returning
        close(client_fd);
        return NULL;
    }
    buf[len] = '\0';

    char method[8], path[1024];
    if (sscanf(buf, "%7s %1023s", method, path) != 2) {
        log_msg(stderr, "[Malformed Request]\n");
        free((void *)docroot); // Free docroot before returning
        close(client_fd);
        return NULL;
    }

    log_msg(stdout, "[Request] %s %s\n", method, path);

    if (strcmp(method, "GET") != 0) {
        dprintf(client_fd,
            "HTTP/1.0 405 Method Not Allowed\r\nContent-Type: text/plain\r\n\r\nOnly GET supported.\n");
        free((void *)docroot); // Free docroot before returning
        close(client_fd);
        return NULL;
    }

    if (strstr(path, "..")) {
        dprintf(client_fd,
            "HTTP/1.0 403 Forbidden\r\nContent-Type: text/plain\r\n\r\nAccess denied.\n");
        free((void *)docroot); // Free docroot before returning
        close(client_fd);
        return NULL;
    }

    if (strcmp(path, "/") == 0) strcpy(path, "/index.html");

    char fullpath[2048];
    join_path(fullpath, docroot, path, sizeof(fullpath));
    log_msg(stdout, "[DEBUG] Full path resolved: %s\n", fullpath);

    enum hash_algo algo = requested_hash(buf);
    if (algo != HASH_NONE)
        serve_hash(client_fd, fullpath, algo);
    else
        serve_file(client_fd, fullpath);

    free((void *)docroot); // Free docroot after use
    close(client_fd);
    return NULL;
}

int main(int argc, char *argv[]) {
    setvbuf(stdout, NULL, _IONBF, 0);  // Disable stdout buffering

    // A client that disconnects mid-response would otherwise kill
    // the whole server with SIGPIPE; write() just returns an error.
    signal(SIGPIPE, SIG_IGN);

    if (argc != 4) {
        fprintf(stderr, "Usage: %s <host> <port> <document_root>\n", argv[0]);
        exit(1);
    }

    const char *host = argv[1];
    int port = atoi(argv[2]);
    const char *docroot = argv[3];

    int server_fd = socket(AF_INET, SOCK_STREAM, 0);
    if (server_fd < 0) perror("socket"), exit(1);

    int opt = 1;
    setsockopt(server_fd, SOL_SOCKET, SO_REUSEADDR, &opt, sizeof(opt));

    struct sockaddr_in addr = {0};
    addr.sin_family = AF_INET;
    addr.sin_port = htons(port);
    inet_pton(AF_INET, host, &addr.sin_addr);

    if (bind(server_fd, (struct sockaddr *)&addr, sizeof(addr)) < 0)
        perror("bind"), exit(1);
    if (listen(server_fd, 10) < 0)
        perror("listen"), exit(1);

    log_msg(stdout, "Server listening on %s:%d\n", host, port);

    while (1) {
        int client_fd = accept(server_fd, NULL, NULL);
        if (client_fd < 0) continue;

        client_args *cargs = malloc(sizeof(client_args));
        cargs->client_fd = client_fd;
        strncpy(cargs->docroot, docroot, sizeof(cargs->docroot) - 1);
        cargs->docroot[sizeof(cargs->docroot) - 1] = '\0';

        pthread_t tid;
        if (pthread_create(&tid, NULL, handle_client_thread, cargs) != 0) {
            perror("pthread_create");
            close(client_fd);
            free(cargs);
            continue;
        }

        pthread_detach(tid);  // Auto cleanup
    }

    return 0;
}