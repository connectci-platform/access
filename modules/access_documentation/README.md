# Access Documentation

Imports the MkDocs (Material) markdown in the Support-ACCESS-Docs GitHub
repository into `documentation_page` nodes under `/documentation`.

```bash
ddev drush access-documentation:import                  # from GitHub
ddev drush adocs-import --source=/path/to/checkout      # from a local clone
ddev drush adocs-import --force                         # re-save every page
```

Settings (`access_documentation.settings`): `repository`, `branch` and
`github_key`, the machine name of a Key entity that holds a GitHub token.

An import is skipped when the source revision and renderer version match the
last successful import. Everything is fetched and checked before anything is
written, and node changes happen in a single database transaction. Pages that
leave the navigation are unpublished, not deleted.
