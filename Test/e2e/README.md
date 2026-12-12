# Local browser checks

Run from the suite harness. Reuse its installed Playwright, ImageMagick, Kanboard image and development entrypoint. Use a fresh project-free SQLite volume for every run. The driver uses the default local test admin account. It exits 3 if any projects already exist.

Create a throwaway Docker Compose service with these settings.

| Setting | Value |
|---|---|
| Project and container name | kb-larder-check |
| Image | Same local Kanboard image as scripts/screenshots/docker-compose.shots.yml |
| Port mapping | 127.0.0.1:8186:80 |
| Entrypoint | /bin/bash /usr/local/bin/entrypoint-dev.sh |
| Entrypoint mount | testing/entrypoint-dev.sh to /usr/local/bin/entrypoint-dev.sh read only |
| Data | Fresh named volume for /var/www/app/data |
| Plugins | tmpfs /var/www/app/plugins mode 0777. Mount Larder, Harbor 2.8.0 and Switchboard 1.4.0 read only under their plugin names inside that directory |

After starting the stack wait for the login page. Run the following commands.

```sh
curl -fsSL http://127.0.0.1:8186/ >/dev/null
SHOTS=reports/life-os/larder node Larder/Test/e2e/larder.mjs
```

Tear down the isolated Compose project with its named volume. Repeat with only Larder mounted, setting `STOCK=1 SHOTS=/tmp/larder-stock` for the plain Kanboard fallback. The browser script sets a theme in the test container before each login. All meals and projects are synthetic.
