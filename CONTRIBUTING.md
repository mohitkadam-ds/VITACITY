# Contributing

VITACITY is a private portfolio project. Before proposing a change:

- Keep secrets, populated database exports, logs and personal records out of commits.
- Preserve existing route contracts unless a security fix requires a change; document required client updates.
- Use prepared SQL statements and validate inputs at the API boundary.
- Keep new demo data synthetic and clearly labeled.
- Do not claim test results or integrations that were not run or verified.

There is no Composer or npm test suite in the current project. For PHP changes, run php -l on changed files and test against a disposable local database.