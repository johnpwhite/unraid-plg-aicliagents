#!/bin/bash
# sqlite_copy.sh — one consistent copy of a database that other programs can use now (#1616). Loaded by common.sh (the save of a
# layered home) and backup_home.sh (the home backup). Functions only: loading it changes nothing.

# _sqlite_copy_seconds <db> — how long one copy or check of this database may take: 30 s, and 1 s more for each 10 MB.
_sqlite_copy_seconds() {
    local size
    size="$(stat -c %s -- "$1" 2>/dev/null)" || size=0
    echo $((30 + size / 10485760))
}

# _sqlite_copy_live <db or file: URI> <dest> — one consistent copy of a database that other programs can use now.
# #1616: `sqlite3 .backup` copies in small steps and starts again from the beginning each time another program writes. A large
# database of a busy agent then never ended inside the time limit. With a write-ahead log beside the database, PHP copies it in ONE
# step: it reads one fixed state, and the writers go on. Every other database keeps the command, because one long step there would
# hold the writers. The command is also the second try. An error text goes to stderr.
_sqlite_copy_live() {
    local src="$1" dest="$2" limit
    limit="$(_sqlite_copy_seconds "$src")"
    if [ -f "$src-wal" ] && command -v php >/dev/null 2>&1; then
        # shellcheck disable=SC2016 # PHP code, not shell
        if timeout "$limit" php -d display_errors=0 -r '
            $s = new SQLite3($argv[1], SQLITE3_OPEN_READWRITE); $s->busyTimeout(30000);
            $d = new SQLite3($argv[2]);
            exit($s->backup($d) ? 0 : 1);' -- "$src" "$dest" >/dev/null 2>&1; then
            return 0
        fi
        rm -f "$dest" "$dest-wal" "$dest-shm" "$dest-journal" 2>/dev/null
    fi
    # Forgejo #306: each dot-command is its OWN argument. sqlite3 3.53 (Unraid 7.3.2) reads one argument as ONE command, so
    # ".timeout N" plus a newline plus ".backup" ran only .timeout and exited 0 with no backup written.
    timeout "$limit" sqlite3 "$src" ".timeout 30000" ".backup '$dest'" >/dev/null
}
