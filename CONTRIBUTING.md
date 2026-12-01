# Contributing

Thanks for helping. Bug reports, ideas and pull requests are all welcome.

## Reporting a problem

Open an issue with:

- the plugin version, and your osTicket, PHP and database versions
  (Admin Panel → Dashboard → Information)
- what you did, what you expected, and what happened
- any "Time Tracking" entries from Admin Panel → Dashboard → System Logs, and any browser console errors

Security problems: see [SECURITY.md](SECURITY.md) instead.

## Changing the code

- Read [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md) first. The key rule: **never change osTicket's own
  files**. Everything stays in the plugin folder.
- Keep PHP 8.0 compatible, money in integer cents and time in integer minutes.
- Keep billing logic in the plain PHP classes and add unit tests for it (`php tests/run.php`).
- Run the smoke test against the Docker test copy before opening a pull request.
- By contributing, you agree your contribution is licensed under the GNU GPL v2, like the rest of
  the project.
