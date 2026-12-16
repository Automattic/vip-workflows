# Dependency audit: accepted advisories and overrides

What `npm audit` still reports on purpose, and which npm `overrides` hold the rest down. The [security review rubric](../guides/security-sweep-rubric.md) asks for an owner, a review trigger and a rationale for every accepted advisory; this is that record. Update it whenever an override is added or removed, or an accepted advisory changes.

Owner: VIP Workflows maintainers.

## Accepted advisories

None.

When an advisory is accepted, add a row for it here: the package and version, the advisory, the packages it is in, how it arrives, why it is not reachable, and when to review it again.

## Overrides

Each override lifts a dev or build tool's transitive dependency to a patched release. Each was kept only because the tool that pulls it in still passed its own checks and the built JavaScript stayed byte-identical. Remove an override once the parent package's own range admits a fixed version; `npm ls <package>` shows whether it still applies.

| Package | Override | Clears | Parent | Checked with |
| --- | --- | --- | --- | --- |
| root | `adm-zip` ^0.6.1 | adm-zip advisory | `@wordpress/env` | Predates this record; wp-env still downloads and unpacks sources |
| root | `@wp-playground/storage` › `isomorphic-git` ^1.44.12 | isomorphic-git path traversal advisories | `@wordpress/env` › `@wp-playground/cli` | wp-env boots and runs the integration suites |
| root | `express` › `qs` ^6.17.1 | qs denial-of-service advisories | `@wordpress/env` › `@wp-playground/cli` | wp-env boots; express parses query strings |
| root | `rimraf@^5` › `glob` ^14.0.4 | glob advisory | `@wordpress/env` › `rimraf` | wp-env's `rimraf( path )` calls delete as before |
| `vip-workflows`, `workflow-tool-checklist` | `copy-webpack-plugin` › `serialize-javascript` ^7.1.4 | serialize-javascript advisories | `@wordpress/scripts` webpack config | The build still copies the DataViews and design-token CSS |
| `vip-workflows`, `workflow-tool-checklist` | `markdownlint-cli` › `js-yaml` ^5.5.0, `smol-toml` ^1.9.1 | js-yaml and smol-toml advisories | `@wordpress/scripts` › `markdownlint-cli` | `wp-scripts lint-md-docs` still lints and reports |
| `vip-workflows`, `workflow-tool-checklist` | `micromark-extension-math` › `katex` ^0.18.2 | katex advisory | `markdownlint-cli` › `markdownlint` | As above |
| `vip-workflows`, `workflow-tool-checklist` | `minimatch@^10.0.0` → ^11.0.7 | minimatch ReDoS advisory | ESLint config loading, typescript-eslint | Lint covers the same files with the same findings |
| `vip-workflows`, `workflow-tool-checklist` | `glob@^10.0.0` → ^14.0.4 | glob advisory | Jest coverage, typescript-eslint | Jest runs the same suites; coverage still works |
| `vip-workflows` | `glob@^13.0.0` → ^14.0.4 | glob advisory | Jest 30 (`jest-config`, `jest-runtime`, `@jest/reporters`) | As above |

## Reviewing Dependabot pull requests

Dependabot opens security updates only (`.github/dependabot.yml`). Its `cooldown` option applies to version updates and not to security updates, so a person applies the hold. Before you merge one of its pull requests:

- **Hold a new release.** Do not merge a version that was published less than 7 days ago. Write on the pull request the date after which it can merge. `npm view <package> "time[<version>]"` gives the date of publication.
- **Check the publisher.** The version must have the same npm publisher as the version before it: `npm view <package>@<version> _npmUser`.
- **Check the provenance.** If the version before it has a provenance statement, this version must have one too: `npm view <package>@<version> dist.attestations.provenance --json`. No output means there is none.
- **Read the lockfile change.** Each changed entry must resolve to `registry.npmjs.org`, and no changed package can add a script that runs at install time.
- **Close a pull request that moves a `@wordpress/*` package to a new major.** Dependabot does this when an advisory is on a transitive package and the fix is only in a newer major of its `@wordpress/*` parent. It does not bring the other `@wordpress/*` packages with it, so `npm ci` fails. No `ignore` rule stops this pull request. Do the upgrade by hand as its own change, or add the advisory to the accepted advisories above.

## Checking

From each of the repository root, `vip-workflows/` and `workflow-tool-checklist/`:

```sh
npm audit
npm audit --omit=dev
```

The full audit should list only the accepted advisories above. When it lists something else, either fix it or add it here with the same detail.
