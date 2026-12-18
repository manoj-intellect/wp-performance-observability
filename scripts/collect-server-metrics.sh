#!/usr/bin/env bash
# WP Performance Observability: optional server snapshot collector (read-only).
#
# Appends one JSON line per interval to <log-dir>/server/server-YYYY-MM-DD.jsonl
# (UTC) with CPU, load, memory, swap, disk, network and, optionally, PHP-FPM,
# MySQL and Redis figures. A value that cannot be read is written as null.
#
# It only READS: /proc, df, ps, an optional PHP-FPM status URL on localhost,
# `mysqladmin extended-status` with your existing client config, and
# `redis-cli INFO`/`PING`. No root needed. It installs nothing, changes no
# configuration and restarts nothing. Run it from SSH or cron, never from PHP.
#
#   scripts/collect-server-metrics.sh --log-dir=DIR [--interval=60] [--hours=48]
#       [--fpm-status-url=http://127.0.0.1/fpm-status] [--mysql] [--redis]
#       [--retention-days=7] [--max-file-mb=25] [--once]
#
# Cron (one snapshot a minute):
#   * * * * * /path/collect-server-metrics.sh --log-dir=DIR --once --mysql --redis
#
# Redis password, if any: set REDISCLI_AUTH in the environment. Stop with Ctrl+C.
set -u

LOG_DIR=""; INTERVAL=60; HOURS=48; FPM_URL=""; MYSQL=0; REDIS=0; ONCE=0; RETENTION=7; MAX_MB=25
PROC="${WPO_PROC:-/proc}"
for a in "$@"; do
	case "$a" in
		--log-dir=*) LOG_DIR="${a#*=}" ;;
		--interval=*) INTERVAL="${a#*=}" ;;
		--hours=*) HOURS="${a#*=}" ;;
		--fpm-status-url=*) FPM_URL="${a#*=}" ;;
		--retention-days=*) RETENTION="${a#*=}" ;;
		--max-file-mb=*) MAX_MB="${a#*=}" ;;
		--mysql) MYSQL=1 ;;
		--redis) REDIS=1 ;;
		--once) ONCE=1 ;;
		-h|--help) sed -n '2,22p' "$0"; exit 0 ;;
		*) echo "Unknown option: $a" >&2; exit 2 ;;
	esac
done
[ -n "$LOG_DIR" ] || { echo "--log-dir is required (the plugin's private log directory)" >&2; exit 2; }
[ -d "$LOG_DIR" ] || { echo "Log directory does not exist: $LOG_DIR (enable monitoring once to create it)" >&2; exit 2; }
for v in "$INTERVAL" "$RETENTION" "$MAX_MB"; do
	case "$v" in ''|*[!0-9]*) echo "--interval, --retention-days and --max-file-mb must be whole numbers" >&2; exit 2 ;; esac
done
[ "$INTERVAL" -ge 10 ] || { echo "--interval must be at least 10 seconds" >&2; exit 2; }
# The status URL is only ever requested from this machine.
if [ -n "$FPM_URL" ] && ! printf '%s' "$FPM_URL" | grep -Eq '^https?://(127\.0\.0\.1|localhost)(:[0-9]+)?/[^@]*$'; then
	echo "--fpm-status-url must point to localhost" >&2; exit 2
fi
umask 027
mkdir -p "$LOG_DIR/server" && chmod 0750 "$LOG_DIR/server" 2>/dev/null
# One collector per log directory.
if command -v flock >/dev/null 2>&1; then
	exec 9>"$LOG_DIR/server/.lock"
	flock -n 9 || { echo "Another collector is already running for $LOG_DIR" >&2; exit 0; }
fi
END=$(( $(date +%s) + $(awk -v h="$HOURS" 'BEGIN{printf "%d", h*3600}') ))

num() { case "$1" in ''|*[!0-9.]*) echo null ;; *) echo "$1" ;; esac; }

# Raw counters as "name value" lines; absent sources produce no lines.
snapshot() {
	[ -r "$PROC/stat" ] && awk '/^cpu /{printf "cpu_total %d\ncpu_user %d\ncpu_system %d\ncpu_idle %d\ncpu_iowait %d\ncpu_steal %d\n",$2+$3+$4+$5+$6+$7+$8+$9,$2+$3,$4+$7+$8,$5+$6,$6,$9} /^procs_running /{print "run_queue",$2}' "$PROC/stat" 2>/dev/null
	[ -r "$PROC/vmstat" ] && awk '/^pswp(in|out) /{print $1,$2}' "$PROC/vmstat" 2>/dev/null
	[ -r "$PROC/diskstats" ] && awk '$3 ~ /^(sd[a-z]+|vd[a-z]+|xvd[a-z]+|nvme[0-9]+n[0-9]+)$/{r+=$4;rs+=$6;rt+=$7;w+=$8;ws+=$10;wt+=$11;if($13>io)io=$13;n++} END{if(n)printf "d_r %d\nd_rs %d\nd_rt %d\nd_w %d\nd_ws %d\nd_wt %d\nd_io %d\n",r,rs,rt,w,ws,wt,io}' "$PROC/diskstats" 2>/dev/null
	[ -r "$PROC/net/dev" ] && awk -F'[: ]+' 'NR>2{sub(/^ +/,""); if($1!="lo"){rx+=$2;tx+=$10;n++}} END{if(n)printf "net_rx %.0f\nnet_tx %.0f\n",rx,tx}' "$PROC/net/dev" 2>/dev/null
}

declare -A P C
read_counters() { local k v; C=(); while read -r k v; do C[$k]=$v; done < <(snapshot); }

# delta NAME: difference since the previous snapshot, empty when unavailable.
delta() { [ -n "${C[$1]:-}" ] && [ -n "${P[$1]:-}" ] && echo $(( C[$1] - P[$1] )); }
# calc EXPR VALUES...: awk arithmetic, null when any input is missing.
calc() {
	local expr="$1"; shift
	for v in "$@"; do [ -n "$v" ] || { echo null; return; }; done
	awk -v a="${1:-0}" -v b="${2:-0}" -v c="${3:-0}" "BEGIN{ v=($expr); if (v==\"\") print \"null\"; else printf \"%.2f\", v }" 2>/dev/null || echo null
}

prune() {
	find "$LOG_DIR/server" -maxdepth 1 -type f -name 'server-*.jsonl' -mtime "+$RETENTION" -delete 2>/dev/null
}

read_counters; for k in "${!C[@]}"; do P[$k]=${C[$k]}; done
T_PREV=$(date +%s.%N)
sleep 1
while :; do
	read_counters
	T_NOW=$(date +%s.%N)
	DT=$(awk -v a="$T_NOW" -v b="$T_PREV" 'BEGIN{d=a-b; printf "%.3f", (d>0?d:1)}')
	J=""
	add() { J="$J,\"$1\":$2"; }

	CT=$(delta cpu_total); [ "${CT:-0}" -gt 0 ] 2>/dev/null || CT=""
	add cpu_pct "$(calc '100*(b-a)/b' "$(delta cpu_idle)" "$CT")"
	add cpu_user_pct "$(calc '100*a/b' "$(delta cpu_user)" "$CT")"
	add cpu_system_pct "$(calc '100*a/b' "$(delta cpu_system)" "$CT")"
	add iowait_pct "$(calc '100*a/b' "$(delta cpu_iowait)" "$CT")"
	add steal_pct "$(calc '100*a/b' "$(delta cpu_steal)" "$CT")"
	add run_queue "$(num "${C[run_queue]:-}")"
	L1=""; L5=""; L15=""
	[ -r "$PROC/loadavg" ] && read -r L1 L5 L15 _ < "$PROC/loadavg"
	add load1 "$(num "$L1")"; add load5 "$(num "$L5")"; add load15 "$(num "$L15")"

	MT=""; MA=""; ST=""; SF=""
	if [ -r "$PROC/meminfo" ]; then
		read -r MT MA ST SF < <(awk '/^MemTotal:/{t=$2}/^MemAvailable:/{a=$2}/^SwapTotal:/{s=$2}/^SwapFree:/{f=$2}END{print t,a,s,f}' "$PROC/meminfo")
	fi
	add mem_total_mb "$(calc 'a/1024' "$MT")"
	add mem_available_mb "$(calc 'a/1024' "$MA")"
	add mem_used_pct "$(calc '100*(a-b)/a' "$MT" "$MA")"
	add swap_total_mb "$(calc 'a/1024' "$ST")"
	if [ "${ST:-0}" -gt 0 ] 2>/dev/null; then add swap_used_pct "$(calc '100*(a-b)/a' "$ST" "$SF")"; else add swap_used_pct null; fi
	add swap_in_pages_s "$(calc 'a/b' "$(delta pswpin)" "$DT")"
	add swap_out_pages_s "$(calc 'a/b' "$(delta pswpout)" "$DT")"

	DR=$(delta d_r); DW=$(delta d_w)
	add disk_util_pct "$(calc 'a/(b*10) > 100 ? 100 : a/(b*10)' "$(delta d_io)" "$DT")"
	add disk_read_mb_s "$(calc 'a*512/1048576/b' "$(delta d_rs)" "$DT")"
	add disk_write_mb_s "$(calc 'a*512/1048576/b' "$(delta d_ws)" "$DT")"
	# No operations in the interval means no latency to report.
	if [ "${DR:-0}" -gt 0 ] 2>/dev/null; then add disk_read_await_ms "$(calc 'a/b' "$(delta d_rt)" "$DR")"; else add disk_read_await_ms null; fi
	if [ "${DW:-0}" -gt 0 ] 2>/dev/null; then add disk_write_await_ms "$(calc 'a/b' "$(delta d_wt)" "$DW")"; else add disk_write_await_ms null; fi
	add disk_used_pct "$(num "$(df -P "$LOG_DIR" 2>/dev/null | awk 'NR==2{sub(/%/,"",$5);print $5}')")"
	add net_rx_mb_s "$(calc 'a/1048576/b' "$(delta net_rx)" "$DT")"
	add net_tx_mb_s "$(calc 'a/1048576/b' "$(delta net_tx)" "$DT")"

	# PHP-FPM process memory (only processes this user may see).
	read -r FN FK < <(ps -eo rss=,comm= 2>/dev/null | awk '$2 ~ /^php-fpm/{n++;k+=$1}END{if(n)print n,k}')
	add fpm_processes "$(num "${FN:-}")"
	add fpm_rss_mb "$(calc 'a/1024' "${FK:-}")"

	if [ -n "$FPM_URL" ]; then
		S=$(curl -s --max-time 3 "$FPM_URL" 2>/dev/null || true)
		fpm() { num "$(printf '%s' "$S" | awk -F': *' -v k="$1" '$1==k{print $2; exit}')"; }
		A=$(fpm 'active processes'); TOT=$(fpm 'total processes')
		add fpm_active "$A"; add fpm_idle "$(fpm 'idle processes')"; add fpm_total "$TOT"
		add fpm_queue "$(fpm 'listen queue')"; add fpm_max_queue "$(fpm 'max listen queue')"
		add fpm_max_children_reached "$(fpm 'max children reached')"; add fpm_slow_requests "$(fpm 'slow requests')"
		# Share of existing workers that are busy.
		if [ "$A" != null ] && [ "$TOT" != null ] && [ "$TOT" != 0 ]; then add fpm_busy_pct "$(calc '100*a/b' "$A" "$TOT")"; else add fpm_busy_pct null; fi
	fi
	if [ "$MYSQL" -eq 1 ] && command -v mysqladmin >/dev/null 2>&1; then
		ES=$(mysqladmin extended-status 2>/dev/null || true)
		my() { num "$(printf '%s' "$ES" | awk -F'|' -v k="$1" '{n=$2;v=$3;gsub(/ /,"",n);gsub(/ /,"",v)} n==k{print v; exit}')"; }
		add mysql_threads_running "$(my Threads_running)"; add mysql_threads_connected "$(my Threads_connected)"
		add mysql_slow_queries_total "$(my Slow_queries)"; add mysql_questions_total "$(my Questions)"
		add mysql_row_lock_waits_total "$(my Innodb_row_lock_waits)"; add mysql_buffer_pool_reads_total "$(my Innodb_buffer_pool_reads)"
		add mysql_tmp_disk_tables_total "$(my Created_tmp_disk_tables)"
	fi
	if [ "$REDIS" -eq 1 ] && command -v redis-cli >/dev/null 2>&1; then
		RI=$(timeout 3 redis-cli INFO 2>/dev/null | tr -d '\r' || true)
		rd() { num "$(printf '%s' "$RI" | awk -F: -v k="$1" '$1==k{print $2; exit}')"; }
		add redis_used_mb "$(U=$(rd used_memory); [ "$U" = null ] && echo null || calc 'a/1048576' "$U")"
		add redis_connected_clients "$(rd connected_clients)"; add redis_blocked_clients "$(rd blocked_clients)"
		add redis_evicted_keys_total "$(rd evicted_keys)"; add redis_hits_total "$(rd keyspace_hits)"; add redis_misses_total "$(rd keyspace_misses)"
		# Round trip including redis-cli start-up: an upper bound, not server latency.
		B=$(date +%s%N)
		if [ "$(timeout 3 redis-cli PING 2>/dev/null)" = PONG ]; then add redis_ping_ms "$(calc '(a-b)/1000000' "$(date +%s%N)" "$B")"; else add redis_ping_ms null; fi
	fi

	TS=$(date -u +%Y-%m-%dT%H:%M:%S.000Z)
	F="$LOG_DIR/server/server-$(date -u +%Y-%m-%d).jsonl"
	if [ -f "$F" ] && [ "$(wc -c < "$F")" -ge $(( MAX_MB * 1048576 )) ]; then
		i=1; while [ -e "${F%.jsonl}.$i.jsonl" ]; do i=$(( i + 1 )); done
		mv "$F" "${F%.jsonl}.$i.jsonl"
	fi
	[ -f "$F" ] || { : > "$F"; chmod 0640 "$F" 2>/dev/null; prune; }
	printf '{"schema":1,"stream":"server","ts":"%s","source":"collect-server-metrics.sh","interval_s":%s,"cores":%s%s}\n' \
		"$TS" "$INTERVAL" "$(num "$(nproc 2>/dev/null)")" "$J" >> "$F"
	[ "$ONCE" -eq 1 ] && break
	[ "$(date +%s)" -lt "$END" ] || break
	T_PREV=$T_NOW; P=(); for k in "${!C[@]}"; do P[$k]=${C[$k]}; done
	sleep "$INTERVAL"
done
