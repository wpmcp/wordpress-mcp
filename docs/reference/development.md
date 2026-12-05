# Developing the WordPress MCP plugin

Moved from the repository README; the short overview is in [README.md](../../README.md) and the index of these pages in [docs/reference/README.md](README.md).

## Development

```bash
composer install       # install dev dependencies
composer lint          # PSR-12 with WordPress-idiomatic naming
composer standard      # the coding standard (docs/CODING-STANDARD.md)
composer check:flavors # the release-flavor class guard, in seconds
```

The test suite lives in a private repository, mounted at `tests/` as a git submodule the way `pro/` is. Maintainers run it locally (the pre-push hook in `.githooks/` runs the full local gate before every push), and the private repository's CI runs it nightly. GitHub Actions here runs the static gates: the public-tree guard, lint, the drift check, compliance and Plugin Check. The rules for shared code and release flavors are in [CONTRIBUTING.md](../../CONTRIBUTING.md).
