# Gickers.sh
<div class="text-center">
  <img src="assets/logo - text.png" width="50%">
</div>
A terminal-first, self-hostable Git forge and isolated container deployment platform.

Inspired by [Charmbracelet Soft Serve](https://github.com/charmbracelet/soft-serve), **gickers.sh** combines a pure-Go SSH gateway (`gickers-ssh`) with a modular **PHP 8.4+ / Symfony 8.1** application, **Doctrine ORM** (SQLite WAL or PostgreSQL 16), **FrankenPHP / Caddy**, a reactive **Terminal UI** (`symfony/tui` + Termstrap FFI), and a **gVisor-sandboxed Docker Compose deployment engine**.

---

## Highlights

- **SSH-First CLI & Interactive TUI** — Manage users, keys, tokens, repositories, governance rules, wiki pages, and deployments entirely over SSH, or browse repositories interactively in a Tokyo Night TUI (`ssh <host>` or locally via `bin/soft browse`).
- **Git & Git LFS over SSH and HTTP(S)** — Full Git smart/dumb HTTP, SSH transport (`git-upload-pack`, `git-receive-pack`, `git-upload-archive`), Go module discovery (`?go-get=1`), raw blob streaming (`GET /{repo}/raw/{ref}/{path}`), push-to-create, repository forking & mirroring (with hourly scheduled sync), and built-in Git LFS (HTTP batch/objects/locks + `git-lfs-authenticate` over SSH).
- **Zero-Password Identity & Granular Tokens** — SSH public key authentication, unified `signup | bash` / `signup | iex` client onboarding (`~/.ssh/config` with `ControlMaster` multiplexing and `RequestTTY auto`), backup-password recovery (`recover`), single-use magic links for the web UI (`web login`), and scoped/repo-restricted/single-use Personal Access Tokens (`ss_...`).
- **Namespace Isolation & Governance** — Four access levels (`no-access`, `read-only`, `read-write`, `admin-access`), per-repo collaborators, private/hidden repositories (`404` privacy on unreadable repos), `<username>/<repo>` namespace isolation for non-admin users, glob-based branch protections (`--no-force`, `--no-delete`, `--admins-only`), and server-side SSH/GPG commit signature verification.
- **Isolated Container Deployment Engine** — Turn any repository with a `Dockerfile` or `compose.yaml` into live containers inside an isolated Docker-in-Docker engine (`deploy-dockerd`) hardened with **gVisor (`runsc`)**, an outbound anti-SSRF `DOCKER-USER` iptables firewall, `CAP_DROP ALL`, CPU/RAM/PID quotas, libsodium-encrypted env vars, automatic Caddy HTTPS (Let's Encrypt / ZeroSSL), and auto-deploy on `git push`.
- **Hooks, Webhooks, Built-in Wiki & Web UI** — Server-side Git hooks, async HMAC-signed HTTP webhooks with SSRF protection and retries, a built-in Markdown wiki accessible over SSH / TUI / Web, and a lightweight Tokyo Night web UI with strict CSP and zero external trackers.

---

## Quick Start & Installation

### 1. One-Shot Production Deployment (VPS or Local)

Deploy a full production **gickers.sh** stack (Docker CE & Compose, PostgreSQL 16, FrankenPHP/Caddy with automatic HTTPS, `gickers-ssh`, `deploy-dockerd`, OpenSSH transition to port `2222`, UFW firewall, and systemd service) with the interactive wizard:

```bash
# Fresh Linux / macOS host (no PHP or clone required)
curl -fsSL https://raw.githubusercontent.com/gickerssh/gickers.sh/main/scripts/install.sh | bash

# Fresh Windows host (PowerShell)
irm https://raw.githubusercontent.com/gickerssh/gickers.sh/main/scripts/install.ps1 | iex
```

You can also fetch the installer directly from any running **gickers.sh** instance:

```bash
# Over SSH
ssh gickers.sh install | bash
ssh gickers.sh install --domain code.example.com --yes | bash

# Over HTTP(S)
curl -fsSL https://gickers.sh/install | bash
irm https://gickers.sh/install | iex
```

Or run it locally from a cloned checkout:

```bash
php bin/console server:install
# Equivalently:
make server-install
# Or:
./scripts/deploy-vps.sh
```

> Pass `--dry-run` to preview the deployment steps without modifying the system, or `--help` to inspect all installer flags (`--domain`, `--dir`, `--mode docker|native`, `--ssh-port`, `--http-port`, `--https-port`, `--admin-key`, `--admin-user`, `--skip-docker`, `--skip-sshd-switch`, `--skip-firewall`, `--skip-systemd`).

---

### 2. Docker Compose Stack

[compose.yaml](compose.yaml) builds one shared container image (Go `gickers-ssh` gateway + PHP 8.4 / FrankenPHP) plus an isolated Docker-in-Docker deploy engine (`docker/deploy-engine`), orchestrated into six services:

| Service | Role |
| :--- | :--- |
| `postgres` | PostgreSQL 16 database (`gickers-db` volume) |
| `init` | One-shot bootstrap (`serve --only=init`: data dirs, migrations, cache warmup, admin/wiki seed, Caddy route reconciliation) |
| `http` | FrankenPHP worker mode serving the Web UI, Git/LFS HTTP, and Caddy automatic TLS (`:80`, `:443`) |
| `ssh` | Pure-Go `gickers-ssh` gateway (`${SSH_PORT:-22}:2223`) |
| `worker` | Symfony Messenger consumer (`async` webhooks/deploys + `scheduler_default` mirror sync & health checks) |
| `deploy-dockerd` | Isolated DinD daemon running user deployments under **gVisor (`runsc`)** with an anti-SSRF `DOCKER-USER` firewall |

```bash
# 1. Create .env.docker from the template and edit APP_SECRET, APP_DOMAIN, and SOFT_SERVE_INITIAL_ADMIN_KEYS
make docker-env

# 2. Build and start the full stack
make docker-up

# Useful Docker Compose targets
make docker-watch    # Hot-reload watch mode for development
make docker-ps       # Check service status
make docker-logs     # Tail logs (optional: SERVICE=http|ssh|worker|init|postgres|deploy-dockerd)
make docker-migrate  # Apply Doctrine migrations in Postgres
make docker-down     # Stop the stack (add ARGS=-v to remove volumes)
```

If you are migrating from a local SQLite setup (`.data/gickers-sh.db` + `.data/repos`), start the Docker stack and run:

```bash
make docker-import
```

---

### 3. Local Development (Host / SQLite)

#### Prerequisites

- **PHP `>= 8.4`** with extensions: `ffi`, `mbstring`, `pcntl`, `posix` (plus `pdo_sqlite` or `pdo_pgsql`)
- **Composer 2**
- **Go `>= 1.22`** (to compile `bin/gickers-ssh` from `cmd/gickers-ssh`)
- **`git`** (optional: `git-lfs`, `gpg`, `frankenphp`, `bore`)

#### Run Locally

```bash
# Check toolchain (and optionally install bore)
make setup

# Install PHP dependencies
make install

# Build bin/gickers-ssh, run migrations, and launch SSH + HTTP + Messenger worker
make run
```

By default (configured in [.env](.env), override in `.env.local`), `make run` starts:
- **SSH (`gickers-ssh`)** on `127.0.0.1:2223` (`ssh://localhost:2223`)
- **HTTP** on `127.0.0.1:23232` (`http://localhost:23232`, using `frankenphp` if installed or PHP's built-in server fallback)
- **Messenger worker** (`async` + `scheduler_default`)
- **SQLite database & data directory** under `.data/` (`.data/gickers-sh.db`, `.data/repos/`, `.data/lfs/`, `.data/ssh/`, `.data/hooks/`)

`make run` automatically registers your local `~/.ssh/id_ed25519.pub` or `~/.ssh/id_rsa.pub` as the initial `admin` user key via `SOFT_SERVE_INITIAL_ADMIN_KEYS`.

Other useful host commands:

```bash
make debug       # Run with LOG_LEVEL=debug and verbose process command lines
make browse      # Open the local repository in the interactive TUI (bin/soft browse)
make publish     # Expose local SSH publicly via bore.pub (ports 2220–2229)
```

---

## Configuration

**gickers.sh** is configured via environment variables (`.env` / `.env.local` on host, `.env.docker` in Docker) mapped into `App\Shared\Infrastructure\Config\ServerSettings` ([config/packages/gickers_sh.yaml](config/packages/gickers_sh.yaml)).

### Environment Variables

#### Core & Identity

| Variable | Description | Local Default (`.env`) |
| :--- | :--- | :--- |
| `SOFT_SERVE_NAME` | Server display name shown in TUI and Web UI | `"Gickers.sh"` |
| `SOFT_SERVE_DATA_PATH` | Root directory for repos, LFS, keys, hooks, logs, and SQLite DB | `.data` |
| `SOFT_SERVE_SSH_LISTEN_ADDR` | TCP listen address for `gickers-ssh` | `127.0.0.1:2223` |
| `SOFT_SERVE_SSH_PUBLIC_URL` | Public SSH URL advertised to clients | `ssh://localhost:2223` |
| `SOFT_SERVE_HTTP_LISTEN_ADDR` | TCP listen address for HTTP server | `127.0.0.1:23232` |
| `SOFT_SERVE_HTTP_PUBLIC_URL` | Public HTTP(S) URL for cloning, LFS, and `go-get` | `http://localhost:23232` |
| `SOFT_SERVE_INITIAL_ADMIN_KEYS` | Newline-separated SSH public keys seeded onto `admin` | `""` |
| `SOFT_SERVE_INITIAL_ADMIN_TOKEN` | Optional one-time bootstrap token to claim `admin` via `signup -t` | `""` |

#### Access, LFS & Webhook Policy

| Variable | Description | Default |
| :--- | :--- | :--- |
| `SOFT_SERVE_ANON_ACCESS` | Fallback anonymous access (`no-access`, `read-only`, `read-write`, `admin-access`) | `read-only` |
| `SOFT_SERVE_ALLOW_KEYLESS` | Fallback setting for keyless HTTP / anonymous access (`true`/`false`) | `true` |
| `SOFT_SERVE_ALLOW_SIGNUP` | Fallback setting for self-service SSH signup (`true`/`false`) | `true` |
| `SOFT_SERVE_LFS_ENABLED` | Enable Git LFS batch, transfer, and locking endpoints | `true` |
| `SOFT_SERVE_WEBHOOK_ALLOW_LIST` | Comma-separated IPs/CIDRs permitted for private webhook targets | `""` |

> **Runtime policy precedence:** Once configured at runtime via SSH (`settings ...`) or console (`bin/console server:settings ...`), policy settings are stored in the `server_settings` database table and take precedence over the `SOFT_SERVE_ANON_ACCESS`, `SOFT_SERVE_ALLOW_KEYLESS`, `SOFT_SERVE_ALLOW_SIGNUP`, and `deploy-policy` defaults.

#### Database, Web / TLS & Deploy Engine

| Variable | Description | Notes |
| :--- | :--- | :--- |
| `DATABASE_URL` | Doctrine DBAL connection string | `sqlite:///%kernel.project_dir%/.data/gickers-sh.db` (or Postgres 16 in Docker) |
| `MESSENGER_TRANSPORT_DSN` | Symfony Messenger transport DSN | `doctrine://default?auto_setup=0` |
| `APP_DOMAIN` | Production domain used by Caddy & `HostResolver` | `gickers.sh` in [.env.docker.example](.env.docker.example) |
| `HTTP_PORT` / `HTTPS_PORT` / `SSH_PORT` | Host port mappings in [compose.yaml](compose.yaml) | `80` / `443` / `22` |
| `CADDY_TLS` / `ACME_EMAIL` / `ACME_CA` | Caddy TLS directive and ACME settings | Automatic Let's Encrypt + ZeroSSL fallback when `CADDY_TLS=""` |
| `DOCKER_HOST` | Docker socket/TCP endpoint used by the deploy orchestrator | `tcp://deploy-dockerd:2375` |
| `DEPLOY_GATEWAY_HOST` | Gateway host Caddy routes deployed container ports to | `deploy-dockerd` |
| `DEPLOY_DOCKER_RUNTIME` | OCI runtime enforced on user containers | `runsc` (gVisor) |
| `DEPLOY_GVISOR_PLATFORM` | gVisor interception platform inside `deploy-dockerd` | `systrap` |
| `DEPLOY_AUTO_RECONCILE_ON_BOOT` | Requeue active deployments for reconciliation on startup | `true` |
| `GICKERS_SSH_BIN` | Override path to `gickers-ssh` binary | Auto-detected (`/usr/local/bin/gickers-ssh` or `bin/gickers-ssh`) |
| `GICKERS_TUI_*` | Override terminal capability detection (`KITTY_GRAPHICS`, `SYNC_OUTPUT`, `OSC52`, `STYLED_UNDERLINES`, `TEXT_SIZING`) | Auto-detected |

#### Local/Dev Throwaway Open-Access Bootstrap

For isolated local development tooling (e.g., an unauthenticated local Git remote), you can launch the server with full anonymous access:

```sh
SOFT_SERVE_ANON_ACCESS=admin-access \
SOFT_SERVE_ALLOW_KEYLESS=true \
  ./bin/soft serve
```

> **Warning:** Never expose a server configured this way to an untrusted network. Startup logs display a warning banner whenever keyless access is paired with anonymous `admin-access`.

---

## Authentication, Onboarding & Access Control

### Self-Service Signup & Client Setup

`gickers-ssh` authenticates exclusively by SSH public key—no Unix account is created on the server. When self-service signup is enabled, new users can register and configure their local `~/.ssh/config` in a single piped command:

```bash
# Linux / macOS (interactive wizard)
ssh -p 2223 localhost signup | bash

# Windows (PowerShell)
ssh -p 2223 localhost signup | iex

# Pass a desired username directly
ssh -p 2223 localhost signup alice | bash
# or target the username in the SSH connection:
ssh -p 2223 alice@localhost signup | bash

# Already registered? Configure your SSH client on a new machine:
ssh -p 2223 localhost setup | bash

# Or output only the raw ~/.ssh/config snippet (ControlMaster multiplexing, RequestTTY auto, key binding)
ssh -p 2223 localhost setup --raw >> ~/.ssh/config
```

Once `~/.ssh/config` has an entry (for example `Host gickers`), you can drop `-p 2223 localhost` and simply run `ssh gickers ...` and `git clone ssh://gickers/<repo>.git`.

Admins can close or reopen self-registration at any time:

```bash
ssh -p 2223 localhost settings allow-signup false
```

### Account Recovery (Backup Password)

Users can set an optional backup password (stored hashed) to recover their account if they lose their SSH key:

```bash
# Set or update your backup password (interactive TTY or --stdin)
ssh -t -p 2223 localhost user password
cat ~/.recovery-pass | ssh -p 2223 localhost user password alice --stdin

# Recover an account from a new machine and bind its SSH key
ssh -t -p 2223 localhost recover alice
```

### User & SSH Public Key Management

```bash
# Inspect your identity, role, and registered SSH keys
ssh -p 2223 localhost info

# Change your username
ssh -p 2223 localhost set-username alice

# Manage your own SSH public keys (duplicate keys across accounts are rejected)
ssh -p 2223 localhost pubkey list
ssh -p 2223 localhost pubkey add "ssh-ed25519 AAAA... alice@laptop"
ssh -p 2223 localhost pubkey remove "ssh-ed25519 AAAA... old-key"
```

Server admins manage users with `user`:

```bash
ssh -p 2223 localhost user list
ssh -p 2223 localhost user info alice
ssh -p 2223 localhost user create bob -k "ssh-ed25519 AAAA... bob@work" --admin
ssh -p 2223 localhost user set-admin bob false
ssh -p 2223 localhost user set-username bob bob-new
ssh -p 2223 localhost user add-pubkey bob "ssh-ed25519 AAAA... bob@laptop"
ssh -p 2223 localhost user remove-pubkey bob "ssh-ed25519 AAAA... old-key"
ssh -p 2223 localhost user deploy-allow bob true
ssh -p 2223 localhost user delete bob
```

### Personal Access Tokens (`ss_...`)

Personal Access Tokens work across Git over HTTP(S), Git LFS (`Authorization: Bearer <token>`), and SSH (`GICKERS_TOKEN` / `--token`), and support expirations, scopes, repository allowlists, and single-use execution:

```bash
# Create a token (secret is printed once to stdout)
ssh -p 2223 localhost token create "ci-pipeline"

# Create a scoped, expiring, repo-restricted, or single-use token
ssh -p 2223 localhost token create "ci-runner" \
  --expires-in 30d \
  --scope repo:read,lfs \
  --repo alice/my-app \
  --description "CI read + LFS sync" \
  --single-use

# List and revoke tokens (by name or numeric ID)
ssh -p 2223 localhost token list
ssh -p 2223 localhost token delete "ci-runner"
ssh -p 2223 localhost token delete 1
```

Available scopes: `*` / `all`, `admin`, `repo:read` (`read`), `repo:write` (`write`), `repo:admin`, `lfs`.

Using a token with Git over HTTP:

```bash
# Basic auth (token as username or password)
git clone http://ss_98fghi1234abc56789012345678901234de246d7@localhost:23232/alice/my-repo.git

# Or Authorization header: "Authorization: Token <token>" / "Authorization: Bearer <token>"
```

### Passwordless Web Login

Generate a single-use magic link (valid 10 minutes) over SSH to sign into the web UI:

```bash
ssh -p 2223 localhost web login
```

Opening the link sets a `gickers_session` cookie and permanently invalidates the magic link token. Run `ssh -p 2223 localhost web logout` at any time to revoke all active browser sessions.

### Access Levels & Namespace Isolation

- **Access Levels:** `no-access`, `read-only`, `read-write`, `admin-access`.
- **Namespace Policy (`RepoNamespacePolicy`):** Non-admin users must create, fork, import, and rename repositories under their own namespace (`<username>/<repo>`). Root-level names and dot-prefixed names (such as `.soft-serve`) are reserved for server administrators.
- **Privacy (`denyRead`):** Private repositories are invisible in listings and return `404 Not Found` to authenticated users without read access (and `401` auth challenges to anonymous HTTP Git clients).
- **Global Server Settings (Admin):**
  - `settings anon-access [no-access|read-only|read-write|admin-access]`
  - `settings allow-keyless [true|false]`
  - `settings allow-signup [true|false]`
  - `settings deploy-policy [admins-only|authorized|repo-admins]`

---

## Repositories & Git Operations

### Create, Push-to-Create, Fork & Mirror

```bash
# Create a repository explicitly
ssh -p 2223 localhost repo create alice/my-app --private -d "Core backend" -n "My App"

# Or push directly to create on the fly
git remote add origin ssh://localhost:2223/alice/my-app.git
git push origin main

# Fork an existing server repo or external URL
ssh -p 2223 localhost repo fork upstream-project
ssh -p 2223 localhost repo fork https://github.com/org/project.git alice/my-fork --private

# Import or mirror an external repository (with optional Git LFS fetch & SSRF checks)
ssh -p 2223 localhost repo import alice/lib https://github.com/org/lib.git --lfs
ssh -p 2223 localhost repo mirror https://github.com/org/upstream.git alice/upstream-mirror
```

Mirrored repositories are automatically refreshed **hourly** by Symfony Scheduler (`MirrorSyncSchedule` in the `worker` process), or manually via:

```bash
./bin/console soft:repo:sync-mirrors
```

### Repository Management & Collaborators

```bash
# List & inspect (includes clone/fetch counters and disk usage)
ssh -p 2223 localhost repo list          # add -a as admin to include private/hidden
ssh -p 2223 localhost repo info alice/my-app

# Update metadata & visibility
ssh -p 2223 localhost repo description alice/my-app "Updated description"
ssh -p 2223 localhost repo project-name alice/my-app "My App"
ssh -p 2223 localhost repo private alice/my-app true
ssh -p 2223 localhost repo hidden alice/my-app true
ssh -p 2223 localhost repo rename alice/my-app alice/my-app-v2
ssh -p 2223 localhost repo delete alice/my-app-v2

# Collaborators (levels: no-access, read-only, read-write, admin-access)
ssh -p 2223 localhost repo collab add alice/my-app bob read-write
ssh -p 2223 localhost repo collab list alice/my-app
ssh -p 2223 localhost repo collab remove alice/my-app bob
```

### Branches, Tags, Branch Protection & Signed Commits

```bash
# Branches & tags
ssh -p 2223 localhost repo branch list alice/my-app
ssh -p 2223 localhost repo branch default alice/my-app main
ssh -p 2223 localhost repo branch delete alice/my-app feature-old
ssh -p 2223 localhost repo tag list alice/my-app
ssh -p 2223 localhost repo tag delete alice/my-app v1.0.0-rc1

# Protect branches against force-pushes, deletion, or non-admin pushes
ssh -p 2223 localhost repo branch protect alice/my-app main --no-force --no-delete
ssh -p 2223 localhost repo branch protect alice/my-app 'release/*' --admins-only
ssh -p 2223 localhost repo branch unprotect alice/my-app main

# Require cryptographically verified signed commits (SSH or GPG) on push
ssh -p 2223 localhost repo signatures alice/my-app true
```

Both branch protection rules and commit signature verification (checked against registered trusted SSH/GPG keys) are enforced server-side in `pre-receive`. Rejected pushes report the offending ref and reason without mutating the repository.

### Inspecting Files, Commits, Diffs & Search

```bash
# Directory tree & file contents (with syntax highlighting, line numbers, or raw bytes)
ssh -p 2223 localhost repo tree alice/my-app main src/
ssh -p 2223 localhost repo blob alice/my-app main src/Kernel.php -c -l
ssh -p 2223 localhost repo blob alice/my-app main composer.json --raw > composer.json

# Commits, patches, diffs, regex grep & README
ssh -p 2223 localhost repo commit alice/my-app HEAD -c
ssh -p 2223 localhost repo commit alice/my-app HEAD -p > latest.patch
ssh -p 2223 localhost repo diff alice/my-app v1.0.0 v1.1.0
ssh -p 2223 localhost repo grep alice/my-app "TODO:" main
ssh -p 2223 localhost repo readme alice/my-app
ssh -p 2223 localhost about
```

Over HTTP:
- **Raw file endpoint:** `GET /{repo}/raw/{ref}/{path}` (no checkout, gated by read permissions).
- **Go module discovery:** `GET /{repo}?go-get=1` returns `go-import` meta tags.

### Git LFS

Git LFS works out of the box over HTTP (`/{repo}.git/info/lfs/...`) and SSH (`git-lfs-authenticate` issues an ephemeral 1-hour `lfs:download` / `lfs:upload` token pointing at `SOFT_SERVE_HTTP_PUBLIC_URL`), including object verification and LFS file locking (`locks`, `locks/verify`, `locks/{id}/unlock`).

---

## Container Deployment Engine (`repo deploy`)

**gickers.sh** includes a built-in container deployment platform that builds and runs applications directly from Git branches or tags inside an isolated **Docker-in-Docker** daemon (`deploy-dockerd`):

- **Supported specs:** A root `Dockerfile` (synthesizes a single `app` service) or `compose.yaml` (+ optional `compose.override.yaml`) validated by `ComposeAllowlistParser`.
- **Sandboxing & Security:**
  - Containers execute under **gVisor (`runsc`)** (`DEPLOY_DOCKER_RUNTIME=runsc`).
  - `deploy-dockerd` enforces an outbound anti-SSRF `DOCKER-USER` iptables firewall blocking traffic from deployed builds/containers to private RFC 1918 networks, loopback, CGNAT, link-local / cloud metadata (`169.254.169.254`), and the control plane, while blocking cross-bridge container traffic.
  - Hardened generated Compose manifests enforce `no-new-privileges:true`, `cap_drop: [ALL]` with minimal safe capabilities, per-environment networks, bounded restart policies (`on-failure:5` default, `on-failure:10` max), and disallow `privileged`, `cap_add`, `network_mode`, `devices`, and host bind-mounts.
- **Quotas & Secrets:** Configurable CPU, memory, PIDs, max environments, and max services (`DeployQuota` defaults: `1.0` CPU, `512m` RAM, `128` PIDs, `3` environments, `4` services). Secrets are stored encrypted with **libsodium** (`SodiumEnvVarEncryptor`).
- **Automatic HTTPS & Lifecycle:** Custom domains bound to a service and internal container port automatically configure **Caddy** reverse-proxy routes with Let's Encrypt / ZeroSSL TLS. Enabled branches auto-deploy on `git push`, tear down automatically when the branch/tag is deleted, and undergo health reconciliation every 30 seconds.

```bash
# Enable auto-deployment on main
ssh -p 2223 localhost repo deploy enable alice/my-app main

# Store encrypted environment secrets
ssh -p 2223 localhost repo deploy env set alice/my-app main APP_ENV=prod API_KEY=secret
ssh -p 2223 localhost repo deploy env list alice/my-app main
ssh -p 2223 localhost repo deploy env get alice/my-app main API_KEY --reveal
ssh -p 2223 localhost repo deploy env unset alice/my-app main API_KEY

# Attach a custom domain with automatic Caddy TLS
ssh -p 2223 localhost repo deploy domain add alice/my-app main app.example.com --service web --port 80
ssh -p 2223 localhost repo deploy domain list alice/my-app

# Inspect status, stream build/container logs, or control lifecycle
ssh -p 2223 localhost repo deploy status alice/my-app
ssh -p 2223 localhost repo deploy logs alice/my-app main --service web --follow
ssh -p 2223 localhost repo deploy trigger alice/my-app main
ssh -p 2223 localhost repo deploy redeploy alice/my-app main
ssh -p 2223 localhost repo deploy restart alice/my-app main
ssh -p 2223 localhost repo deploy stop alice/my-app main
ssh -p 2223 localhost repo deploy disable alice/my-app main

# Server Admin controls
ssh -p 2223 localhost repo deploy allow alice/my-app true -r "release/*"
ssh -p 2223 localhost repo deploy quota alice/my-app -r main --cpus 1.5 --memory 1g --pids 256
ssh -p 2223 localhost repo deploy exec alice/my-app main web php bin/console doctrine:migrations:migrate -n
```

Inspect deployments, release history, quotas, and logs in the browser at `GET /{repo}/deployments/{ref}`.

---

## Interactive TUI & Web Interface

### Terminal User Interface (`symfony/tui` + Termstrap)

Connect over SSH with no command to launch the full multi-repository TUI, jump straight to a repo with `-t`, or browse any local checkout:

```bash
ssh -p 2223 localhost
ssh -p 2223 localhost -t alice/my-app

# Local repository browser
./bin/soft browse /path/to/repo
```

- **Selection view tabs:** `About`, `Feed`, `My Repositories`, `Profile`, `Wiki`
- **Repository view tabs (`1`–`8`):** `Readme`, `Files`, `Commits`, `Branches`, `Tags`, `Deployments`, `Profile`, `Settings`
- **Shortcuts:** `tab` / `shift+tab` (switch tabs), `1`–`8` (jump to repo tab), `j`/`k`/`↑`/`↓` (navigate), `g`/`G` (top/bottom), `c` (copy the mouse selection or hovered command), `/` (fuzzy search), `w` (open contextual Wiki guide), `m` (toggle mouse mode vs native terminal text selection), `?` (help overlay), `q`/`esc` (back/quit).
- **Text selection:** click-drag inside document content to select arbitrary text across lines; moving beyond the viewport automatically scrolls the document while the selection continues.
- **Rendering:** Tokyo Night styling, persistent Termstrap FFI render worker for Markdown/CSV/TSV/HTML, syntax highlighting (`tempest/highlight`), Kitty graphics/border overlays where supported, and OSC 52 clipboard copying.

### Web Interface

The Twig-rendered web interface uses lightweight local assets (Tokyo Night aesthetic), zero external dependencies or trackers, and a strict Content Security Policy:

| Route | Description |
| :--- | :--- |
| `/` | Onboarding showcase, quick-start SSH commands, and gateway cards |
| `/repos` (`/repositories`) | Public repository catalog |
| `/@{username}` & `/my-repositories` | User repository listing |
| `/{repo}` | Repository README (GFM-rendered, sanitized), 1-click clone bar, interactive SSH CLI palette, and deployment summary |
| `/{repo}/deployments/{ref}` | Deployment status, quotas, domains, env var keys, release history, and logs |
| `/docs` (`/help`) | Interactive documentation for all SSH commands |
| `/wiki` | Built-in server Markdown wiki (with search and admin web editor) |

---

## Server Wiki, Hooks & Webhooks

### Server Wiki

Browse the built-in knowledge base from SSH, TUI, or `/wiki`:

```bash
ssh -p 2223 localhost wiki list
ssh -p 2223 localhost wiki show deploy-guide
ssh -p 2223 localhost wiki search "ssh key"

# Admins can author pages directly via stdin or inline Markdown
cat docs/runbook.md | ssh -p 2223 localhost wiki set ops/runbook --title "Runbook" --category "Ops"
ssh -p 2223 localhost wiki delete ops/runbook
```

### Server-Side Git Hooks

**gickers.sh** installs `pre-receive`, `update`, `post-receive`, and `post-update` dispatchers (`bin/console soft:hook:*`) in every bare repository (re-sync all repos with `make sync-hooks` or `bin/soft admin sync-hooks`).

You can also place global executable hook scripts at `$SOFT_SERVE_DATA_PATH/hooks/<hook-name>` (a starter `update.sample` is created automatically on boot). Hook scripts receive `SOFT_SERVE_REPO_NAME`, `SOFT_SERVE_USERNAME`, `SOFT_SERVE_PUBLIC_KEY`, and `SOFT_SERVE_DATA_PATH`.

### HTTP Webhooks

Configure asynchronous HTTP POST webhooks delivered via Symfony Messenger (up to 3 retries with ×2 exponential backoff):

```bash
ssh -p 2223 localhost repo webhook create alice/my-app https://ci.example.com/hooks -s "my-secret" -e push,branch_tag_create
ssh -p 2223 localhost repo webhook list alice/my-app
ssh -p 2223 localhost repo webhook delete alice/my-app 1
```

- **Events:** `push`, `branch_tag_create`, `branch_tag_delete`, `collaborator`, `repository`, `repository_visibility_change`
- **Headers:** `User-Agent: SoftServe/1.0`, `X-SoftServe-Event`, `X-SoftServe-Delivery` (UUIDv7), and `X-SoftServe-Signature` (`sha256=` HMAC when a secret is set)
- **SSRF Protection:** Outbound requests use Symfony's `NoPrivateNetworkHttpClient` and reject private/loopback targets unless explicitly allowlisted in `SOFT_SERVE_WEBHOOK_ALLOW_LIST`.

---

## Architecture & Development

### Project Layout

```text
cmd/gickers-ssh/          # Pure-Go SSH gateway (Ed25519 host keys, PTY/exec forwarding, SetEnv isolation)
bin/
  soft                    # CLI wrapper (`soft serve`, `soft browse`, `soft admin ...`, `soft hook ...`)
  console                 # Symfony Console entrypoint
docker/deploy-engine/     # Isolated Docker-in-Docker image with gVisor (runsc) + anti-SSRF iptables
scripts/                  # Standalone install.sh, install.ps1, and deploy-vps.sh
src/
  Access/                 # AccessLevel, ServerPolicy, RepoVoter, ServerAdminVoter
  Deploy/                 # ComposeAllowlistParser, GeneratedComposeBuilder, DockerContainerOrchestrator, CaddyReverseProxyRouter, SodiumEnvVarEncryptor
  Identity/               # Users, SSH public keys, scoped AccessTokens, WebLoginTickets, Login/Signup throttlers
  Lfs/                    # Git LFS batch, object storage, ephemeral tokens, locks
  Repo/                   # BareRepositoryStorage, Git reader/writer, branch protection, signature verification, mirror sync, stats
  Shared/                 # ServerSettings, HostResolver, SsrfGuard, ProcessSupervisor, Scheduler
  UI/                     # Console commands, SSH CLI & SshEntrypointCommand, HTTP controllers, Terminal forms, TUI (symfony/tui + Termstrap)
  Webhook/                # Async webhook delivery, HMAC signing, delivery history
  Wiki/                   # Server wiki entities, interpolation, sandboxed Markdown rendering
templates/                # Twig templates for Web UI, TUI, SSH onboarding/installers, and default Wiki pages
```

Module boundaries (`Domain` → `Application` → `Infrastructure` → `UI`, plus ensuring `UI/Http` never imports `UI/Tui` / `libtermstrap`) are strictly enforced with **Deptrac** ([deptrac.yaml](deptrac.yaml)).

### Testing & Static Analysis

```bash
# Run Go tests + PHPUnit suite
make test

# Run end-to-end smoke suite on throwaway ports/data (signup, repo create, SSH push, HTTP clone)
make e2e

# Run all static checks (php-cs-fixer dry-run, PHPStan max, Deptrac, Symfony container/YAML lint)
make lint

# Fix coding style (@Symfony)
make cs

# Smoke-test the Termstrap FFI rendering bridge
make test-render
```

---

## License

[MIT](composer.json)
