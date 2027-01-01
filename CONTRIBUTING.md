# Contributing to AI Share Gallery

Thank you for your interest in contributing to **AI Share Gallery (`ai-static-sites`)**!

## Development Setup

1. Fork and clone the repository.
2. Start the local Docker WordPress test environment:
   ```bash
   ./docker/env.sh seeded
   ```
3. Run the in-memory PHPUnit test suite before and after making changes:
   ```bash
   phpunit -c phpunit.xml.dist
   # or: php /path/to/phpunit.phar -c phpunit.xml.dist
   ```

## Guidelines

- Follow WordPress PHP coding conventions and keep security boundaries intact (see [docs/adr/](./docs/adr/) for key architectural decisions such as dual-domain isolation, atomic upload swaps, and stateless private previews).
- Add or update unit/integration tests under `tests/` for any bug fix or new feature.
- Do not commit secrets, personal domains, `.env` files, or backup archives.
- Keep pull requests focused and include a clear summary of what changed and how it was tested.

## Opening Issues & Pull Requests

- For bug reports, include reproduction steps, PHP/WordPress versions, and relevant logs.
- For feature proposals, explain the use case and whether it affects the dual-domain security model.
- For security vulnerabilities, please follow [SECURITY.md](./SECURITY.md) instead of opening a public issue.
