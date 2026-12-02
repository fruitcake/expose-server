# expose-server

A self-hosted tunneling server for [Expose](https://github.com/exposedev/expose), written in PHP. It gives sites on a
developer's machine a public URL such as `https://myapp-jane.expose.example.com`.

This is a fork of the open-source Expose server with a number of additions:

- **Expose 4 clients** (including the one bundled with Laravel Herd) can connect: the server speaks protocol 2 next to
  protocol 1, so older PHP clients keep working.
- **A subdomain suffix per user**, so two people can both share `myapp` without getting in each other's way.
- **Blocked paths**: debug tools such as Debugbar, Telescope and Clockwork are never reachable through a tunnel.
- **A `restart` command** (also run by `reload`) to pick up new code or configuration under Supervisor.
- Runs on Laravel 13 and PHP 8.4 / 8.5.

The examples below use `expose.example.com` as the server's hostname. Replace it with your own.

## Requirements

- PHP 8.4 or newer, with the `sqlite3` extension
- Composer
- A wildcard DNS record: both `expose.example.com` and `*.expose.example.com` point at the server
- A wildcard TLS certificate for `*.expose.example.com` (and one for `expose.example.com` itself)
- A web server in front that terminates TLS (nginx below) and a process manager (Supervisor below)

## Installing the server

```bash
git clone <repository-url> expose-server
cd expose-server
composer install --no-dev --optimize-autoloader
```

Create a `.env` file in the project root:

```dotenv
# Only let people with an auth token open a tunnel.
VALIDATE_AUTH_TOKENS=true

# Login for the admin dashboard. Without both, nobody can log in.
ADMIN_USERNAME=admin
ADMIN_PASSWORD=choose-a-long-password

# Optional: where the SQLite database lives. Keep it outside the release
# directory when your deployments replace that directory.
DB_DATABASE=/home/forge/expose.example.com/storage/expose.db
```

Start the server:

```bash
php expose-server serve expose.example.com 127.0.0.1 --port=8080
```

The first argument is the hostname tunnels are created under, the second the address to listen on. With nginx in front
on the same machine, `127.0.0.1` keeps the port closed to the outside.

The admin dashboard is at `https://expose.expose.example.com` (the `expose` subdomain of the server's hostname). Create
a user there for everyone who may share sites. Each user gets an auth token, which they need on their own machine.

## Configuration

Settings live in `config/expose-server.php`. The ones this fork adds or changes:

| Setting | What it does |
| --- | --- |
| `validate_auth_tokens` | Read from `VALIDATE_AUTH_TOKENS`. Accepts `true`/`false`, `1`/`0`, `on`/`off`. |
| `users` | The dashboard login, read from `ADMIN_USERNAME` and `ADMIN_PASSWORD`. |
| `database` | Path of the SQLite database, read from `DB_DATABASE`. |
| `blocked_paths` | Paths that are never passed on to a shared site. See below. |
| `reserved_subdomains` | Subdomains nobody can claim. |
| `on_demand_tls.always_allow_hosts` | Extra hosts that may get a certificate when you use Caddy's on-demand TLS. |

Code and configuration are read once when the server starts. After changing either, [restart the server](#restarting).

### A subdomain suffix per user

When auth tokens are validated, the name of the user is added to the subdomain they ask for. Jane sharing `myapp` gets
`myapp-jane.expose.example.com`, and John gets `myapp-john.expose.example.com`.

The suffix is left out when:

- the subdomain already contains the name (`jane-myapp`, `myapp-jane`, or just `jane`),
- the user reserved that subdomain in the dashboard,
- the tunnel uses a custom domain, or
- auth tokens are not validated, so the server does not know who is connecting.

### Blocked paths

A request for a blocked path gets a `403` from the server and never reaches the developer's machine. The default list
covers `/_debugbar`, `/telescope`, `/clockwork`, `/__clockwork`, `/horizon`, `/pulse`, `/_ignition`, `/log-viewer`,
`/_profiler`, `/_wdt`, `/.env` and `/.git`.

Each entry blocks the path itself and everything below it, so `/_debugbar` also blocks `/_debugbar/open`. Matching
starts at the root of the site and ignores case, encoded characters, doubled slashes, `..` segments and a leading
`index.php`. An app that is served from a subdirectory (`/shop/_debugbar`) is not covered. Add that path yourself.

The list applies to every tunnel on the server.

### Connections close after each response

The server answers one request per visitor connection. Responses carry `Connection: close` so browsers and HTTP clients
open a new connection for the next request instead of reusing one the server is about to close.

## Restarting

```bash
php expose-server restart
```

This asks the running server to stop. It does so within a few seconds and exits with code `0`. Your process manager
then starts it again with the new code and configuration, the same way `queue:restart` works for Laravel queue workers.

Laravel's `reload` command does the same, so a deploy script that already ends with `reload` needs no change:

```bash
php expose-server reload
```

Open tunnels are closed by a restart. People sharing a site have to start `expose share` again.

The process manager has to restart the server after a clean exit. For Supervisor that means `autorestart=true`. The
default, `unexpected`, leaves the server stopped.

## Supervisor

```ini
[program:expose-server]
command=php expose-server serve expose.example.com 127.0.0.1 --port=8080
directory=/home/forge/expose.example.com
user=forge
numprocs=1
autostart=true
autorestart=true
startsecs=1
stopwaitsecs=10
redirect_stderr=true
stdout_logfile=/home/forge/.forge/expose-server.log
```

Run exactly one process. Tunnels are kept in memory, so a second process would not know about the tunnels of the first.

## nginx

nginx terminates TLS for the hostname and all its subdomains and passes everything to the server on port 8080.

```nginx
map $http_upgrade $connection_upgrade {
    default upgrade;
    ''      close;
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;

    server_name expose.example.com *.expose.example.com;

    ssl_certificate     /etc/nginx/ssl/expose.example.com/server.crt;
    ssl_certificate_key /etc/nginx/ssl/expose.example.com/server.key;

    # Optional: nginx refuses uploads over 1 MB unless told otherwise.
    # client_max_body_size 100m;

    location / {
        proxy_pass             http://127.0.0.1:8080;
        proxy_read_timeout     60;
        proxy_connect_timeout  60;
        proxy_redirect         off;

        # Pass responses on as they come in.
        proxy_buffering off;

        # Allow the use of websockets
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-Port $server_port;
        proxy_set_header Host $host;
        proxy_cache_bypass $http_upgrade;
    }
}

server {
    listen 80;
    listen [::]:80;
    server_name expose.example.com *.expose.example.com;

    return 301 https://$host$request_uri;
}
```

What matters here:

- `Host` has to be passed on unchanged. The server picks the tunnel from the subdomain.
- The `Upgrade` and `Connection` headers are needed for the clients' control connection and for websockets of shared
  sites.
- `X-Forwarded-Proto` tells the server that visitors use HTTPS. Without it, shared sites generate `http://` links with
  port 8080 in them.
- The 60 second read timeout is enough for the clients' control connection, because client and server ping each other.
  It does cut off a request that waits longer than that for a response, and a websocket of a shared site that stays
  silent that long. Raise `proxy_read_timeout` if you run into either.

TCP sharing (`expose share-port`) does not go through nginx. Visitors connect directly to the port the server hands out,
so those ports have to be reachable from outside.

## Laravel Forge

1. **Site.** Create a site for `expose.example.com` and turn on **Allow wildcard sub-domains**. Pick a project type
   without a framework, since nothing is served from a `public` directory. Install this repository on it.
2. **Certificate.** Request a Let's Encrypt certificate for `expose.example.com` and `*.expose.example.com`. A wildcard
   certificate is issued through a DNS challenge, so Forge asks for the API credentials of your DNS provider.
3. **Environment.** Put the variables from [Installing the server](#installing-the-server) in the site's environment
   file.
4. **nginx.** Open the site's nginx configuration. Keep the lines Forge manages (`listen`, `server_name`, the `ssl_*`
   lines and the `include forge-conf/...` lines). Add the `map` block from above at the very top of the file, outside
   `server { }`. Remove the `root`, `index`, PHP and static file `location` blocks, and put the `location / { ... }`
   block from above in their place.
5. **Daemon.** Under the server's *Daemons* (Forge's name for Supervisor programs), add:

   | Field | Value |
   | --- | --- |
   | Command | `php expose-server serve expose.example.com 127.0.0.1 --port=8080` |
   | Directory | `/home/forge/expose.example.com` |
   | User | `forge` |
   | Processes | `1` |
   | Stop seconds | `10` |

   Forge writes the Supervisor configuration with `autorestart=true`, which is what `restart` and `reload` rely on. If
   the server has several PHP versions, use the full binary name, such as `php8.4`.
6. **Deploy script.** End it with the restart, so every deployment runs the new code:

   ```bash
   cd /home/forge/expose.example.com
   git pull origin $FORGE_SITE_BRANCH
   $FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader

   $FORGE_PHP expose-server restart
   ```

   With zero-downtime deployments the release directory changes on every deploy. Point the daemon's directory at the
   `current` symlink and set `DB_DATABASE` to a path outside the releases.

## Connecting a client

Everyone who wants to share sites does this once on their own machine. Expose 4 (standalone or the one in Laravel Herd)
and the older PHP client both work.

1. Publish the client's configuration file:

   ```bash
   expose publish
   ```

   This creates `~/.expose/config.php`.

2. Open `~/.expose/config.php` and add the server, make it the default, and fill in your auth token:

   ```php
   'servers' => [
       'my-server' => [
           'host' => 'expose.example.com',
           'port' => 443,
       ],
   ],

   'default_server' => 'my-server',

   'auth_token' => 'the-token-from-the-admin-dashboard',
   ```

   `my-server` is a name you choose yourself. It only has to be the same in both places.

3. Share a site:

   ```bash
   expose share http://myapp.test --subdomain=myapp
   ```

   The site is now available at `https://myapp-yourname.expose.example.com`.

## Development

```bash
composer install
vendor/bin/phpunit
```

The tests run on PHP 8.4 and 8.5 in GitHub Actions.

## License

MIT. See [LICENSE](LICENSE).
