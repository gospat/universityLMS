<!-- BEGIN BELLS UNIVERSITY LMS LOCAL WORKFLOW -->
# Bells University LMS — repository workflow

This repository is the Bells University of Technology Moodle application (the
`local/ulms_*` plugins and the `ulms_university` theme). **This first section is
the institutional Git workflow for this fork.** Everything below it is the
upstream Moodle community contribution guide and governs contributions to
Moodle core, not to this repository.

> **Local addition.** This section is not part of upstream Moodle. Re-apply it
> after a Moodle upgrade, in the same way as the documented `lib/setup.php`
> session guard.

## Branching model

`main` is the single authoritative, production-ready branch. It is the only
branch that is ever deployed. Development, fixes and reviews happen on
short-lived branches and reach `main` only through a reviewed pull request.

1. `main` is the single production-ready branch.
2. Every new development task starts from the latest `main`.
3. Use short-lived feature or fix branches (`feature/…`, `fix/…`, `review/…`).
4. Keep each branch focused on one defined task.
5. Synchronise a branch with `main` (rebase or merge) before integration.
6. All completed work is submitted through a pull request.
7. Required CI checks must pass before merging.
8. Obtain approval before merging any production-bound change.
9. Delete temporary branches after the change is integrated and verified.
10. Do not leave completed improvements indefinitely on a separate branch.
11. Do not force-push to `main`.
12. Do not automatically deploy changes to production from CI.
13. Production deployment remains the responsibility of the production
    administrator.

## Release flow

1. `git switch -c feature/<task> origin/main`
2. Commit the focused change.
3. `git push -u origin feature/<task>` and open a pull request targeting `main`.
4. Wait for the required CI jobs to pass (see below).
5. Obtain review approval, then merge. Do not merge without approval.
6. Delete the branch after merge and verification.

The `ULMS CI` workflow (`.github/workflows/ulms-ci.yml`) runs on every push and
on every pull request targeting `main`. The merge gate is the `phpunit-required`
job together with the `syntax` job. `phpunit-full` and `coding-standard` are
advisory and report pre-existing backlog without blocking a merge.

## Recommended branch protection for `main`

- Require a pull request before merging; require at least one approval.
- Require the `PHP syntax and Composer validation` and
  `PHPUnit required (Moodle 4.5, PHP 8.3, MySQL 8)` status checks to pass.
- Require branches to be up to date with `main` before merging.
- Require linear history; disallow force pushes and branch deletion on `main`.
- Restrict who can push to `main`; no direct pushes.

## Production configuration

`config.php` is tracked so a fresh checkout can be initialised, but it is
**not** the production configuration. The production server holds a locally
modified `config.php` that is never committed and never overwritten.

- Never commit database credentials, Redis passwords, SMTP credentials, API
  secrets, environment files, Moodle session data or database dumps.
- A deployment must not `git checkout` over production `config.php`. Preserve
  the server's existing configuration and secret-file integration on every
  deploy, and keep the production Redis ACL and authentication fallback
  behaviour unchanged.

<!-- END BELLS UNIVERSITY LMS LOCAL WORKFLOW -->

# Contributing to Moodle

[Moodle][1] is made by people like you. We are members of a big worldwide community of developers, designers, teachers, testers, translators and many more. We work in universities, schools, companies and other places. You are very welcome to join us and contribute to the project.

There are many ways that you can contribute to Moodle, not just through development. See our [community contribution guide][2] for some of the many ways that you can help.

## Github

> [!NOTE]
> Please do not open pull requests via Github.

All issues should be reported via, and patched provided to the [Moodle Tracker][3].

The Moodle [Github][4] repository is a clone of the official Moodle repository, whcih can be found at https://git.moodle.org.

## Moodle core bug fixes and new features

Over the years, Moodle has developed a mature process for reporting, reviewing, and accepting patches. This is fully documented in our [documentation on  development processes][6], but in summary:

- Every bug fix or new feature must have a tracker issue.
- You publish the branch implementing the fix or new feature in your public clone of the moodle.git repository (typically on Github).
- Your patch is peer-reviewed, discussed, integrated, tested and then released as a part of one of our weekly releases.
- New features are developed on the `main` branch. Bug fixes are also backported to currently supported maintenance (stable) branches.

> [!IMPORTANT]
> Please do not publish security issues, or patches releating to them publicly.
> See our [Responsible Disclosure Policy][5] for more information.


## Moodle plugins

Moodle has a framework for additional plugins to extend its functionality. We
have a Moodle plugins directory <https://moodle.org/plugins/> where you can
register and maintain your plugin. Plugins hosted in the plugins directory can
be easily installed and updated via the Moodle administration interface.

* You are expected to have a public source code repository with your plugin
  code.
* After registering your plugin in the plugins directory it is reviewed before
  being published.
* You are expected to continuously release updated versions of the plugin via
  the plugins directory. We do not pull from your code repository; you must do
  it explicitly.

For further details, see <https://moodledev.io/general/community/plugincontribution>.

[1]: https://moodle.org
[2]: https://moodledev.io/general/community/contribute
[3]: https://tracker.moodle.org
[4]: https://github.com/moodle/moodle
[5]: https://moodledev.io/general/development/process/security
[6]: https://moodledev.io/general/development/process
