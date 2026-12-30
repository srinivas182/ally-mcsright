# Automatic deploys from GitHub

Every merge to `main` is deployed to production on its own (`.github/workflows/deploy-production.yml`). Code on `main`
has already passed CI in its pull request, so the deploy does not wait for another test run.

How it works: GitHub connects to the server with an SSH key that can run **only** `scripts/ops/deploy-from-github.sh`
(the `command=` in `authorized_keys`). That script takes the deploy lock, runs `scripts/ops/deploy.sh main` (backup,
build, database updates, health check, automatic rollback), writes the full output to `/var/log/rightally-deploy.log`,
and purges Cloudflare's cache when `CF_PURGE_TOKEN` and `CF_ZONE_ID` are in `.env`. GitHub's log only shows a short
summary.

## One-time set-up

On the server, as root:

```bash
cd /opt/rightally && bash scripts/ops/deploy.sh            # brings deploy-from-github.sh onto the server
ssh-keygen -t ed25519 -N "" -C "github-deploy-rightally" -f /root/.ssh/rightally_deploy
echo "command=\"/opt/rightally/scripts/ops/deploy-from-github.sh\",no-port-forwarding,no-X11-forwarding,no-agent-forwarding,no-pty $(cat /root/.ssh/rightally_deploy.pub)" >> /root/.ssh/authorized_keys
sshd -T | grep -iE '^(port|permitrootlogin) '              # note the port; root must be "yes", "without-password" or "forced-commands-only"
ssh-keyscan -p <port> 69.49.228.140 2>/dev/null           # copy the output for DEPLOY_KNOWN_HOSTS
cat /root/.ssh/rightally_deploy                            # copy it for DEPLOY_SSH_KEY, then:
shred -u /root/.ssh/rightally_deploy                       # the server doesn't need the private half
```

In GitHub, repository **Settings › Secrets and variables › Actions**:

| Secrets              | Value                                              |
| -------------------- | -------------------------------------------------- |
| `DEPLOY_HOST`        | `69.49.228.140`                                    |
| `DEPLOY_USER`        | `root`                                             |
| `DEPLOY_PORT`        | the SSH port (leave out if 22)                     |
| `DEPLOY_KNOWN_HOSTS` | the `ssh-keyscan` output                           |
| `DEPLOY_SSH_KEY`     | the private key, including the BEGIN and END lines |

Then, on the **Variables** tab, add `AUTO_DEPLOY` = `on`. Until it is `on`, nothing deploys.

Optional, to purge Cloudflare automatically: a Cloudflare API token with **Zone › Cache Purge › Purge** on rightally.app,
put in the server's `.env` as `CF_PURGE_TOKEN=…` and `CF_ZONE_ID=…`.

## Day to day

- **Watch a deploy:** GitHub › Actions › _Deploy to production_. Full details: `tail -n 200 /var/log/rightally-deploy.log`.
- **Deploy again without a merge:** Actions › Deploy to production › _Run workflow_.
- **Pause:** set the GitHub variable `AUTO_DEPLOY` to `off`, or put `AUTO_DEPLOY=off` in the server's `.env`.
- **Manual deploys still work:** `cd /opt/rightally && bash scripts/ops/deploy.sh`.
- **Images:** GitHub builds them (Actions › _Build the images_) and stores the last 10 in its registry, private to
  the repository. The server pulls the one for the merged commit with a login that only lasts while the GitHub job
  runs, then signs out. If the pull fails, the server builds the image itself, as before. The GitHub summary shows the
  free disk space before and after, and the images kept (two releases).
- **Live checks (30 Dec 2026):** after every deploy, every day (03:53 India time) and on demand, GitHub's _Live
  checks on rightally.app_ signs in to the test brokerage **QA Realty** (owner `qa-owner@example.test` with two-step
  sign-in, agents `qa-agent@` and `qa-agent2@example.test`) and opens every menu page as the owner and as an agent,
  plus each fixed QA item. There is no fixed password: each run makes a random password and two-step key, the deploy
  key's `qa-open` sets them, and `qa-lock` replaces them with a random one nobody knows when the run ends. A failure
  opens an issue labelled `live-check`; screenshots are in the run's artifact (14 days). `QA_CHECKS=off` in the
  server's `.env` turns it off. QA Realty belongs to no one, pays for nothing, and its addresses cannot receive mail.
- **Turn it off for good:** remove the `command="…deploy-from-github.sh"` line from `/root/.ssh/authorized_keys`.
