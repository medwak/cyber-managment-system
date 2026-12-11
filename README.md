# Cyber Cafe Management System

Locks PCs until time is bought, counts the time, bills services, controls internet per PC through a MikroTik
router, takes cash and M-Pesa, and balances each shift.

```
server/   PHP 8 + PostgreSQL dashboard, billing, agent API, M-Pesa, router control, background worker
agent/    Windows PC agent (service + lock screen), C# source, build and install scripts
router/   MikroTik RouterOS v7 setup script
```

## What has and has not been tested

Tested on Linux, against a real PostgreSQL database:
- 53 billing and payment checks (`server/tests/logic.php`): pricing, minimum charges, extensions, pauses,
  outage handling, vouchers, repeated or underpaid M-Pesa callbacks, shift cash, worker expiry.
- 40 end-to-end checks through the real web pages and agent API (`server/tests/http.sh`): login, CSRF,
  staff vs owner rights, every main action, enrolment.
- The agent's service logic run under Mono against the real server: enrolment, heartbeat, local countdown,
  server-down behaviour (keeps counting, locks at zero), commands, local endpoint.
- Router and M-Pesa requests checked against **mock** servers, not a real router or Safaricom.

**Not tested** (needs real hardware or accounts): the Windows lock-screen window, the keyboard blocking, the
sign-out watchdog, and the Windows service install, because there is no Windows machine here. The agent
compiles at C# 5 level with Mono's compiler, but I have not run it through Microsoft's `csc`. The RouterOS
script and the real M-Pesa (Daraja) calls are untested. **Do the pilot on 2 or 3 PCs first** (step 6 below).

## 1. Server (Ubuntu or Debian, on the counter mini PC)

```sh
sudo apt install nginx php-fpm php-pgsql php-curl php-mbstring postgresql openssl
sudo -u postgres psql -c "CREATE USER cybercafe PASSWORD 'choose-a-password'" -c "CREATE DATABASE cybercafe OWNER cybercafe"

sudo mkdir -p /opt/cybercafe && sudo cp -r server /opt/cybercafe/
cd /opt/cybercafe/server
sudo cp config.sample.php config.php          # edit: database password, shop name
sudo chown root:www-data config.php && sudo chmod 640 config.php
sudo -u www-data php bin/install.php          # asks for the owner username and password

sudo sh deploy/make-cert.sh 10.0.10.2         # prints the thumbprint for the PCs
sudo cp deploy/nginx.conf /etc/nginx/sites-available/cybercafe
sudo ln -s /etc/nginx/sites-available/cybercafe /etc/nginx/sites-enabled/ && sudo nginx -t && sudo systemctl reload nginx
sudo cp deploy/cybercafe-worker.service /etc/systemd/system/ && sudo systemctl enable --now cybercafe-worker
```

If nginx cannot reach PHP, change `fastcgi_pass` to your socket, for example `/run/php/php8.3-fpm.sock`.
The **worker is required**: it ends expired sessions and keeps the router in step.

Backups: run `deploy/backup.sh` nightly from cron as the `postgres` user and copy the dumps off the machine.

## 2. Router (MikroTik, RouterOS v7)

Read `router/setup.rsc` and edit it for your port layout before importing it. It creates the three networks,
the firewall rules (PCs reach the internet only while their address is in the `allowed` list), the
isolation rules, and the API user. Back up the router first. Then export the certificate it creates, copy it to
`/etc/cybercafe/router.crt`, and set `mikrotik.enabled => true` in `config.php`.

Add one static DHCP lease per PC, matching the MAC and IP you enter in Settings. Until the router is switched
on in `config.php`, the system still locks and bills PCs; it just does not cut the internet.

## 3. Dashboard first run

Log in as the owner, then in **Settings** add: your computers (name, MAC, IP), your prices, your services,
and attendant accounts. Starter prices are only examples.

Each attendant opens a **Shift** (cash in the drawer) before selling anything, and closes it with a cash count.

## 4. PCs

Per PC, in Windows 10/11:

1. Copy the `agent` folder over, open it, run `build.cmd` (uses the compiler that ships with Windows).
2. In an elevated PowerShell: `.\install.ps1 -Server https://10.0.10.2 -Code <code from Settings> -Thumbprint <from make-cert.sh>`
3. Make a **standard (non-admin)** account for customers, set it to sign in automatically if you want a kiosk.
   Your admin account (the one you ran install from) is never locked.
4. Harden the customer account: Local Group Policy for non-administrators, remove Task Manager, Registry
   tools and Command Prompt; set a BIOS password and disable USB boot.

## 5. M-Pesa (optional)

Needs a Daraja app from Safaricom (sandbox first). Fill in the `mpesa` block of `config.php`. Safaricom must
reach `callback_url` over public HTTPS, so run a tunnel from the server to `127.0.0.1:8081` (the second block
in `nginx.conf`, which exposes only the callback). Keep the secret part of the URL long and random. The system
also asks Safaricom about any payment whose callback never arrives. Without M-Pesa prompts you can still take
M-Pesa by typing the code from the customer's message: it is held as *unverified* until the owner confirms it
under Reports.

## 6. Pilot

Put 2 or 3 PCs live for a week. Check, as a customer: lock, voucher login, time running out, pulling the power
plug mid-session (the session pauses and the attendant resumes it), and killing the lock screen from Task
Manager (you should be signed out within about 25 seconds). Compare each shift's cash count with the report.

## Things to know

- **Threat model:** this stops ordinary customers. A determined, technical customer on a Windows account can
  find ways around any lock screen. The router is the real control (no session means no internet), and the
  PC agent is the convenience layer. For stricter kiosks use Windows Assigned Access.
- **Customer files** are not wiped between sessions. Use a profile-reset or disk-restore tool on the PCs.
- **No session, no internet** is enforced for the *client PCs* network. The guest Wi-Fi voucher system is the
  router's own Hotspot feature (see the end of `setup.rsc`), not this app.
- Prices are never edited, only retired and re-added, so old bills stay correct.
- Unpaid bills stay on the Floor page until paid or written off by the owner. Every free time grant, refund,
  void, write-off, payout and price change is in the audit log (Reports).
- Handle personal data lightly: the system stores no customer names, browsing, screens or keystrokes. M-Pesa
  phone numbers are kept on payment records.
