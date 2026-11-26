# Ubuntu/Debian VPS deployment

The collector runs as a `systemd` service and stores its persistent database and match files in `/var/lib/dota-observer/data`. The installer also serves the frontend through Nginx and PHP-FPM on loopback only, so you can view it through an SSH tunnel without exposing the dashboard publicly.

## Requirements

Install PHP CLI with cURL and SQLite support:

```sh
sudo apt update
sudo apt install -y nginx php-cli php-curl php-fpm php-sqlite3
```

## Docker deployment (recommended on this VPS)

The VPS runs the collector and dashboard from `/home/burningyolo/dota-observer`. Keep the server's `.env` and `data/` directory there; they contain runtime configuration and persistent collector data and must not be replaced during code deployments. For a first install, copy the project files, create `.env` from `.env.example`, set its permissions to `600`, and start the services:

```sh
cd ~/dota-observer
cp .env.example .env
chmod 600 .env
docker compose up -d --build
```

The Compose setup runs the collector and dashboard in separate containers. Both restart after a VPS reboot. The database and match files remain in `data/` on the host. The dashboard is published on port 8181, so browse to `http://<VPS-IP>:8181`.

The settings page is at `/settings.php` and uses the password configured by `SETTINGS_PASSWORD_HASH` in the server's `.env`. The dashboard and raw match data do not require login. Restrict port 8181 in your VPS provider firewall to trusted IPs if you want private access. For private access, keep the port on loopback and use an SSH tunnel instead.

The dashboard's **Download all data** button downloads a `.tar.gz` archive of the SQLite database and final match JSON files. The download requires signing in through the settings page; configure `SETTINGS_PASSWORD_HASH` to enable it.

On an existing install, change the minimum MMR on the settings page. Its saved SQLite value takes precedence over `MIN_MMR` in `.env`; that environment value only seeds a new database. The collector applies saved settings on its next cycle and logs `Minimum MMR updated to 5000` when the value changes. A 5,000 minimum includes matches averaging 5,000 and above; the feed is used only to discover newly finished matches.

```powershell
ssh -i "$env:USERPROFILE\.ssh\id_ed25519" -N -L 8080:127.0.0.1:8181 burningyolo@104.207.67.207
```

Check the service and logs:

```sh
docker compose ps
docker compose logs -f collector
```

Stop both containers without deleting collected data with `docker compose down`.

## Hostinger shared-hosting deployment with GitHub Actions

`.github/workflows/deploy-hostinger.yml` tests the project and deploys on each push to `main`. It copies `public/` and `script.php` into the configured domain's `public_html/`. The runtime data directory is `public_html/data/`; its `.htaccess` denies direct web access, and the root `.htaccess` blocks `.env` and web requests to the CLI-only `script.php`. The workflow never uploads `.env` or match data. If the previous deployment has data in the app directory's `data/`, the workflow copies it into `public_html/data/` on the first deploy where the destination database does not exist. The dashboard shows the latest 10 one-shot collector runs with their status and API-request count; each run links to method, endpoint path, HTTP result, and duration details. Request query values, headers, and response bodies are not stored.

1. Generate a dedicated SSH key on your computer:

   ```powershell
   ssh-keygen -t ed25519 -C "github-actions-dota-observer" -f "$env:USERPROFILE\.ssh\dota-hostinger-actions" -N ""
   ```

2. Add the contents of `dota-hostinger-actions.pub` as an authorized SSH key for your Hostinger account (hPanel → **Advanced → SSH Access**).
3. Pin the server host key. After verifying the server fingerprint, get the known-host entry for the SSH host and port:

   ```powershell
   ssh-keygen -F "[HOST]:PORT" -f "$env:USERPROFILE\.ssh\known_hosts"
   ```

   Save the matching known-host line; do not use an unverified `ssh-keyscan` result.
4. In GitHub, open **Settings → Secrets and variables → Actions → Secrets**. Add repository secrets `HOSTINGER_SSH_PRIVATE_KEY` (the private key file contents), `HOSTINGER_KNOWN_HOSTS` (the verified known-host line), `HOSTINGER_HOST`, `HOSTINGER_PORT`, `HOSTINGER_USER`, and `HOSTINGER_APP_DIR`. The app directory is relative to the SSH home directory, for example `domains/example.com`.
5. Push a commit to `main`. The workflow runs tests first, then deploys the site and collector. Check the **Actions** tab for the result.
6. Create `public_html/.env` on the server and keep it out of Git. The deployment workflow does not upload or overwrite it. Protect it with `chmod 600 /absolute/path/to/public_html/.env`. Configure a Hostinger cron job to load it and run one collector cycle:

   ```sh
   set -a && . /absolute/path/to/public_html/.env && set +a && php /absolute/path/to/public_html/script.php --once
   ```

   Set the cron schedule in hPanel; `--once` runs one cycle and exits. For example, a 5-minute interval runs 12 times an hour. Use shell-compatible `NAME=value` entries in `.env`.

## Systemd deployment (requires sudo)

Copy the project tree to a temporary directory on the VPS, including its local `data/` folder. From that directory, run:

```sh
sudo bash deploy/install-vps.sh
```

The installer copies the app to `/opt/dota-observer`, imports local collector data only when the VPS has no database yet, installs the systemd collector and web services, and starts them. It never overwrites an existing VPS database. Edit `/etc/dota-observer/collector.env` if you need different collection settings. Keep any real API key only in that server-side file.

## Resume the existing collection

For an existing VPS database, stop the service before copying data. Copy the local `data/` directory to `/var/lib/dota-observer/data` on the VPS, preserving `collector.sqlite` and `final/`. Then set ownership and start the service:

```sh
sudo systemctl stop dota-collector
sudo chown -R dota-collector:dota-collector /var/lib/dota-observer
sudo systemctl start dota-collector
```

If this is a first install, copy data before the first service start. The unit creates the state directory automatically.

For an existing systemd install, update the minimum MMR on the settings page; its saved SQLite value takes precedence over `MIN_MMR` in `/etc/dota-observer/collector.env`. The collector applies saved settings on its next cycle and logs `Minimum MMR updated to 5000` when the value changes. The discovery feed does not backfill matches that have already left the feed.

## Check and control it

```sh
sudo systemctl status dota-collector
sudo journalctl -u dota-collector -f
sudo systemctl restart dota-collector
sudo systemctl stop dota-collector
```

On reboot, systemd starts the collector again and it resumes from the SQLite state. The service does not make any extra API calls beyond those made by `script.php`.

## Open the UI over SSH

On your Windows PC, keep this PowerShell command running:

```powershell
ssh -i "$env:USERPROFILE\.ssh\id_ed25519" -N -L 8080:127.0.0.1:8080 burningyolo@104.207.67.207
```

Then open <http://localhost:8080>. The web server only listens on the VPS loopback interface; no public HTTP port needs to be opened. Close the SSH window to end the tunnel.
