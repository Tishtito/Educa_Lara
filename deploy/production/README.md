Server files for production (codepasstech-uno, elimupass.co.ke). How to use
them: `docs/prod-deploy.md`. Staging uses the files one directory up.

- `build-package.sh`: run by CI; builds the package the server receives.
- `api-release.sh`: installed on the server by hand; installs each package.
- `setup-root.sh`: one-time root set-up. Installs everything else here except
  `env.production.example` and the `*-deploy.conf` files, which belong to `tito`
  and need no root.
