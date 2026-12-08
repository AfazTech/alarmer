#!/usr/bin/env bash
# Run only against fresh disposable MariaDB/Redis Unix sockets, never a live installation.
set -euo pipefail
umask 077
cd "$(dirname "$0")/../.."
[[ "$(id -u)" != 0 && "${ALARMER_HTTP_SMOKE:-}" == 1 && "${APP_ENV:-}" == testing && "${DB_CONNECTION:-}" == mysql && "${DB_DATABASE:-}" == alarmer_test && -z "${DB_URL:-}" && -S "${DB_SOCKET:-/nonexistent}" && -S "${REDIS_HOST:-/nonexistent}" && ! -e .env ]]
d=$(mktemp -d /tmp/alarmer-http.XXXXXX)
fpm= nginx_pid=
cleanup() {
  [[ -z "$nginx_pid" ]] || kill "$nginx_pid" 2>/dev/null || true
  [[ -z "$fpm" ]] || kill "$fpm" 2>/dev/null || true
  [[ -z "$nginx_pid" ]] || wait "$nginx_pid" 2>/dev/null || true
  [[ -z "$fpm" ]] || wait "$fpm" 2>/dev/null || true
  rm -rf "$d"
}
trap cleanup EXIT
export CACHE_STORE=redis SESSION_DRIVER=database QUEUE_CONNECTION=redis APP_DEBUG=false
php artisan migrate --force >/dev/null
php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (Illuminate\Support\Facades\DB::table("users")->exists() || Illuminate\Support\Facades\DB::table("workspaces")->exists() || Illuminate\Support\Facades\Queue::connection("redis")->size("ingestion") !== 0) throw new RuntimeException("Not a fresh test installation");
$owner=app(App\Modules\Identity\Application\InitializeOwner::class)->execute("HTTP smoke","http@example.invalid","test-only-password","Disposable");
$workspace=App\Modules\Identity\Infrastructure\Workspace::firstOrFail();
$key=app(App\Modules\Identity\Application\ApiKeys::class)->issue($owner,$workspace->id,"HTTP reader",1,["workspace:read","events:read"]);
$source=app(App\Modules\Ingestion\Application\Sources::class)->create($owner,$workspace->id,"HTTP source","native");
echo json_encode(["workspace"=>$workspace->id,"key"=>$key,"source"=>$source],JSON_THROW_ON_ERROR);
' > "$d/fixture.json"
port=$(python3 -c 'import socket; s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1]);s.close()')
export APP_URL="http://127.0.0.1:$port"
cat > "$d/fpm.conf" <<EOF
[global]
pid = $d/fpm.pid
error_log = $d/fpm.log
daemonize = no
[www]
listen = $d/fpm.sock
pm = static
pm.max_children = 4
clear_env = no
catch_workers_output = yes
EOF
cat > "$d/nginx.conf" <<EOF
pid $d/nginx.pid;
error_log $d/nginx.log;
worker_processes 1;
daemon off;
events { worker_connections 128; }
http {
  include /etc/nginx/mime.types;
  access_log off;
  client_body_temp_path $d/client;
  proxy_temp_path $d/proxy;
  fastcgi_temp_path $d/fastcgi;
  uwsgi_temp_path $d/uwsgi;
  scgi_temp_path $d/scgi;
  server {
    listen 127.0.0.1:$port;
    root $PWD/public;
    index index.php;
    client_max_body_size 1m;
    location ~ /\. { deny all; }
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location = /index.php {
      include /etc/nginx/fastcgi_params;
      fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
      fastcgi_pass unix:$d/fpm.sock;
    }
    location ~ \.php$ { return 404; }
  }
}
EOF
php-fpm8.3 --fpm-config "$d/fpm.conf" --nodaemonize > "$d/fpm-stdout" 2>&1 & fpm=$!
nginx -t -p "$d/" -c "$d/nginx.conf"
nginx -p "$d/" -c "$d/nginx.conf" > "$d/nginx-stdout" 2>&1 & nginx_pid=$!
for n in $(seq 1 30); do
  if curl --noproxy '*' -fsS "$APP_URL/ready" > /dev/null; then break; fi
  sleep 1
done
curl --noproxy '*' -fsS "$APP_URL/up" >/dev/null
curl --noproxy '*' -fsS "$APP_URL/ready" >/dev/null
python3 - "$d/fixture.json" <<'PY'
import concurrent.futures, datetime, json, os, statistics, sys, time, urllib.error, urllib.request
fixture=json.load(open(sys.argv[1])); base=os.environ["APP_URL"]
opener=urllib.request.build_opener(urllib.request.ProxyHandler({}))
def request(path,token=None,body=None):
    headers={"Accept":"application/json"}
    if token: headers["Authorization"]="Bearer "+token
    if body is not None: headers["Content-Type"]="application/json"
    req=urllib.request.Request(base+path,data=None if body is None else json.dumps(body).encode(),headers=headers)
    start=time.monotonic()
    try:
        with opener.open(req,timeout=15) as res: return res.status,res.read(),time.monotonic()-start
    except urllib.error.HTTPError as e: return e.code,e.read(),time.monotonic()-start
workspace="/api/v1/workspaces/"+fixture["workspace"]
source="/api/v1/events/"+fixture["source"]["id"]
assert request(workspace)[0]==401
assert request(workspace,fixture["key"])[0]==200
assert request("/.env")[0] in (403,404)
assert request(source,fixture["key"],{})[0]==401
def event(n):
    payload={"schema_version":"1.0","event_id":"http-"+str(n),"external_alert_id":"http-"+str(n),"type":"load.http","title":"Test","status":"firing","severity":"critical","occurred_at":datetime.datetime.now(datetime.timezone.utc).isoformat()}
    return request(source,fixture["source"]["token"],payload)
start=time.monotonic()
with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
    results=list(pool.map(event,range(100)))
elapsed=time.monotonic()-start
assert all(r[0]==202 for r in results), {r[0] for r in results}
latencies=sorted(r[2]*1000 for r in results)
print(json.dumps({"http_events":100,"concurrency":4,"elapsed_seconds":round(elapsed,3),"events_per_second":round(100/elapsed,1),"p50_ms":round(statistics.median(latencies),1),"p95_ms":round(latencies[94],1)}))
PY
php artisan alarmer:outbox:relay
php artisan queue:work redis --queue=ingestion --stop-when-empty --sleep=0 --tries=1 --timeout=60 >/dev/null
php -r '
require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (Illuminate\Support\Facades\DB::table("ingress_events")->where("state","normalized")->count()!==100 || Illuminate\Support\Facades\DB::table("deliveries")->exists()) throw new RuntimeException("HTTP smoke fixture counts mismatch");
echo "HTTP_SMOKE_OK: 100 normalized events, zero external deliveries\n";
'

if [[ "${ALARMER_BROWSER_TEST:-0}" == 1 ]]; then
  php artisan cache:clear >/dev/null
  node tests/Integration/browser-smoke.mjs "$d/fixture.json"
  php -r '
  require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  if (Illuminate\Support\Facades\DB::table("rules")->count()!==1 || Illuminate\Support\Facades\DB::table("destination_probes")->exists() || Illuminate\Support\Facades\DB::table("deliveries")->exists() || Illuminate\Support\Facades\DB::table("content_retention_settings")->exists() || Illuminate\Support\Facades\DB::table("report_rollups")->count()!==1) throw new RuntimeException("Browser fixture counts mismatch");
  echo "BROWSER_STATE_OK: one rule, one rollup, no probes or deliveries, retention disabled\n";
  '
fi
