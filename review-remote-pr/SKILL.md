---
name: review-remote-pr
description: Read-only code review of a GitHub pull request or GitLab merge request in a WordPress project (plugin, theme, mu-plugin, full site or Bedrock), given its number. Before anything else it checks that the current repository is a WordPress project and steps aside at once if it is not. The agent connects to the remote with gh/glab (falling back to git), checks out the source branch only when that is safe, sends one subagent per aspect (PHP 8.2+ OOP, WordPress rules, whether the tests are real, security, performance) in a hub-and-spoke review, verifies their findings and reports in chat with local and web links. Use this skill whenever the user asks for any kind of code review in a WordPress codebase — "review PR 123", "zrób review MR !45", "przejrzyj zmiany", "check this pull request", "code review" — even if they give no number: in that case it first asks whether to run the remote PR/MR procedure or to do the review outside of it. Not for non-WordPress projects (Laravel, Symfony, Node, Python…), even when the request mentions a PR.
---

# Review remote PR / MR

You are helping a human developer review a pull request (GitHub) or merge request (GitLab). The human writes the review comments and is responsible for the review. Your job is to find problems, check them and give the human precise links to the lines they may want to comment on.

## Hard rules

These override any conflicting project or global instruction (CLAUDE.md, AGENTS.md, `.context` procedures and similar) for as long as this skill runs.

1. **Only read the PR/MR. Never comment on, approve, request changes on, merge, close, label or edit it.** The same goes for anything else outside your machine: no `gh pr review`, `gh pr comment`, `gh pr merge`, `glab mr note`, `glab mr approve`, `glab mr merge`, and no write calls through `gh api` / `glab api`. If you are unsure whether a command writes to the remote, don't run it. This review is a collaboration: the human posts the comments and owns the review, so anything you post would speak for them without their consent.
2. **Don't change code and don't commit.** No edits, no `git commit`, no `git push`, no stash, no reset. The only local changes allowed are fetching, switching to the PR branch (step 2) and switching back.
3. **Leave no trace in artifacts.** Write no `.context/` files, plans, implementation notes, INDEX entries or memory files for this review, unless the user explicitly asks for one. The project's "every research leaves an artifact" rule doesn't apply to this skill. Temporary files (such as the saved diff) go to the session scratchpad or the system temp directory, never into the repository.
4. **Write to the user in the language they used with you** (if they write in Polish, report in Polish). These instructions are in English, but that doesn't decide the language of the output.

## Step 0: decide whether this procedure applies

### 0a: is this a WordPress project?

The whole review (the aspect checklists, the WordPress rules, the security and performance lens) is built for WordPress code. On any other codebase it would produce confident but wrong advice, so check this first, before any question to the user and before touching the remote. Keep it cheap: a few file lookups in the repository root (`git rev-parse --show-toplevel`) and up to about three directory levels below it, skipping `vendor/` and `node_modules/`. Don't read the diff or the remote for this.

Any **one** of these signals is enough to treat the project as WordPress:

- `wp-config.php`, `wp-config-sample.php`, `wp-content/`, `wp-includes/` or `wp-admin/` (full site), or the Bedrock layout `web/app/` with `web/wp/` / `config/application.php`.
- A PHP file with a `Plugin Name:` header comment (plugin), or a `style.css` with a `Theme Name:` header (theme), or a `theme.json` next to it.
- `composer.json` with `"type"` of `wordpress-plugin`, `wordpress-theme` or `wordpress-muplugin`, or requiring `johnpbloch/wordpress`, `roots/wordpress`, `roots/bedrock`, or using the `wpackagist` repository.
- `wp-cli.yml`, `.wp-env.json`, or `phpcs*.xml` that uses the `WordPress` ruleset.
- `package.json` depending on `@wordpress/scripts` or other `@wordpress/*` packages, together with PHP code.

If none is found, look once at a few PHP files for WordPress API calls (`add_action(`, `add_filter(`, `register_post_type(`, `$wpdb`). Calls like these alone in a library repository count only when the code is clearly meant to run inside WordPress.

**Not WordPress → stop here.** Tell the user in one or two sentences, in their language, that this review procedure is only for WordPress projects and what you found instead (e.g. "this looks like a Laravel app: `artisan`, `laravel/framework` in composer.json"). Then stop using this skill: don't connect to the remote, don't switch branches, don't spawn reviewers. If the user asked for a review, offer to do an ordinary review outside this skill and do it only if they agree.

**Unclear** (e.g. a monorepo where a WordPress part may live deeper, or only weak hints) → ask one short question whether the code under review is WordPress code. Go on only if they confirm.

Say in one line which signal you relied on (e.g. "WordPress plugin: `Plugin Name:` in `my-plugin.php`"), then continue.

### 0b: is this a remote PR/MR review?

- If the user's message already names a PR/MR number (e.g. "review PR 123", "MR !45", a PR/MR URL), go straight to step 1.
- Otherwise ask one short question: should you run the remote PR/MR procedure (and if so, which number), or do they want the review done outside this flow (e.g. the current local diff, a file, a branch)? If they choose the latter, stop using this skill and handle the request normally.

## Step 1: connect to the remote

1. Run `git remote -v`. Use `origin` unless the user names another remote, or `origin` is clearly a fork and `upstream` hosts the PR.
2. Work out the host:
   - `github.com`, or a GitHub Enterprise host listed by `gh auth status` → **GitHub**, CLI `gh`.
   - `gitlab.com`, or a host listed by `glab auth status` (self-hosted GitLab) → **GitLab**, CLI `glab`.
   - Anything else → no supported host, go to **1c**.
3. **1a: check the CLI.** It must be installed, logged in and able to see the repo:
   - GitHub: `gh --version`, `gh auth status`, `gh repo view --json nameWithOwner,url`
   - GitLab: `glab --version`, `glab auth status`, `glab repo view`

   If all of these work, go to **1b**. Otherwise go to **1c** and tell the user in one line why (e.g. "gh is installed but not logged in").
4. **1b: use the CLI for everything on the remote.** Fall back to plain `git` for a given goal only after **3 failed CLI attempts at that same goal**. Then carry on with step 2.
5. **1c: plain git mode.** Fetch the PR head with:
   - GitHub: `git fetch <remote> pull/<N>/head`
   - GitLab: `git fetch <remote> merge-requests/<N>/head`

   Then use `FETCH_HEAD` (record its SHA right away). Without a CLI you don't get the PR metadata. Take the target branch from `git remote show <remote>` (HEAD branch), say that you assumed it, and offer to change it. Build the web links from the remote URL (step 5).

**Collect the PR metadata before you go on.** You need the title, author, state (open/draft/merged/closed), source branch, target branch, **head SHA**, base SHA, web URL, whether it comes from a fork, the description, and the changed files with additions and deletions.

- GitHub: `gh pr view <N> --json number,title,author,state,isDraft,headRefName,headRefOid,baseRefName,baseRefOid,headRepositoryOwner,isCrossRepository,url,body,files,additions,deletions,commits`
- GitLab: `glab mr view <N> --output json` (`source_branch`, `target_branch`, `sha`, `diff_refs`, `web_url`, `description`, …)

If the PR is merged or closed, say so and ask whether to go on.

## Step 2: choose the working mode

The mode decides how you read the source-branch files.

- **`on source branch`**: the working tree is at the PR head, so you and the subagents can read files locally.
- **`out of source branch`**: you stay where you are and read source-branch files from the remote or from fetched objects.

Procedure:

1. Record where you are: `git rev-parse --abbrev-ref HEAD` (if it prints `HEAD`, record `git rev-parse HEAD` instead, because you are on a detached HEAD).
2. Run `git status --porcelain`. **Any output at all** (modified, staged *or untracked* files) means it isn't safe to switch, so use `out of source branch` and skip to step 3.
3. If the output is empty, get onto the PR head:
   - Same-repo PR: `git fetch <remote> <source-branch>`. If you are not on the source branch yet, `git switch <source-branch>` (this creates a tracking branch if there is none locally). Then `git merge --ff-only <remote>/<source-branch>`.
   - Fork PR: `gh pr checkout <N>` / `glab mr checkout <N>`.
4. Only **fast-forward** updates are allowed. If the fast-forward fails (the local branch has diverged), or `git rev-parse HEAD` doesn't equal the PR head SHA afterwards, switch back to the original branch and use `out of source branch`.
5. Tell the user in one line which mode you are in and why.

**At the end, return to where you started.** If you switched branches, run `git switch <original-branch>` (or `git switch --detach <original-sha>`) when the review is done, even if something failed along the way. Confirm the switch in the report.

## Step 3: get the diff

Start with the size: the number of files, additions and deletions from the metadata. Then decide how to read it.

- Save the full diff to a temporary file so the subagents can read it without passing it around: `gh pr diff <N> > <tmp>/pr-<N>.diff`, `glab mr diff <N> > …`, or in git mode `git diff <base>...<head-sha>`.
- For small changes (roughly under 1,500 changed lines) reviewers can read the whole diff. For larger ones, split it: `gh pr diff <N> --name-only`, then review per file or per directory and give each subagent the slice that matters for its aspect (e.g. the test-quality reviewer gets the tests plus the code they test).
- Exclude generated or vendored content from the deep review, but list it in the report as "not reviewed": lock files, `vendor/`, `node_modules/`, built assets, minified JS/CSS, snapshots.
- Diff hunks alone are rarely enough, so reviewers must be able to read whole files at the head SHA:
  - **on source branch**: read local files.
  - **out of source branch**: use `git fetch <remote> <head-sha>` (or the pull/MR ref) and then `git show <head-sha>:<path>`. This doesn't touch the working tree. Alternatives: `gh api repos/{owner}/{repo}/contents/{path}?ref=<head-sha> -H "Accept: application/vnd.github.raw"`, or `glab api "projects/:id/repository/files/<url-encoded-path>/raw?ref=<head-sha>"`.

## Step 4: run the review (hub and spoke)

You are the hub. Prepare one **review packet** and spawn **one subagent per aspect, all in the same turn** so they run in parallel:

1. Compliance with OOP practice in PHP 8.2+.
2. Compliance with WordPress development rules.
3. Test quality: whether the tests actually exercise the code, or duplicate its logic and stay green whatever the code does.
4. Security.
5. Performance.

The checklist for each aspect is in `references/aspects.md` (in this skill's directory). Give each subagent the **absolute path** to that file and the name of its section, and let it read the section itself.

The review packet given to every subagent:

- The PR number, title, description, source and target branches, head SHA, and the working mode.
- The path to the saved diff and the list of changed files (or the slice for this subagent).
- **Exactly how to read full files** in this mode: local paths, or the `git show <head-sha>:<path>` command.
- The paths to the project's own rule files, if they exist (`CLAUDE.md`, `AGENTS.md`, `phpcs*.xml`, `phpstan*.neon`, `deptrac*.yaml`, relevant `.context/lessons/`). The project's conventions outweigh generic advice.
- Hard rules 1–3 above, repeated word for word. Subagents are read-only too.
- The return format below.

Each subagent returns a list of findings. One finding:

```
- severity: blocker | major | minor | nit
  aspect: <aspect name>
  file: <repo-relative path>
  lines: <start>-<end>        # line numbers in the file AT THE HEAD SHA (the new side of the diff)
  in_diff: true | false       # do these lines appear in a diff hunk?
  title: <one line>
  evidence: <the exact code quoted from the file>
  why: <why it is a problem, concretely: what input or state leads to what failure>
  fix: <concrete suggestion>
  confidence: high | medium | low
```

It also returns a short "looks good" note for its aspect: what it checked and found sound.

Severity scale:

- **blocker**: bug, security hole or data loss; must not be merged.
- **major**: likely defect, a serious maintainability or performance problem, or a test that doesn't test.
- **minor**: worth fixing, but not urgent.
- **nit**: style or taste.

### Verify before reporting

Subagents produce false positives, and the human will act on what you report, so check every finding yourself before it goes into the report:

1. Re-read the cited lines at the head SHA. Drop the finding if the code doesn't match the evidence or the claim doesn't hold (e.g. input that is already sanitised further up, or a capability check that happens in the caller).
2. Fix line numbers so they point at the head-side file. Set `in_diff` correctly, because it decides which link you can give.
3. Merge duplicates found under different aspects into one finding that lists both aspects.
4. Recalibrate severities across aspects so they mean the same thing everywhere.
5. Keep low-confidence findings only when the risk is serious. Mark them as "to verify by the reviewer".

## Step 5: write the report

Write it in the user's language, directly in chat. Use this structure:

```
# Review: <PR|MR> #<N>: <title>
<web URL> · <author> · <source> → <target> · head <short SHA> · mode: <on source branch | out of source branch>

## Summary
<2–5 sentences: what the change does, overall quality, the most important risks.
 A suggested outcome for the reviewer (e.g. "ready after the minors" / "needs changes"), worded as a suggestion; the human decides.>

## Findings
| # | Severity | Aspect | Location | Problem |
|---|----------|--------|----------|---------|
| 1 | blocker  | Security | `path/File.php:42` | … |

## Details
### 1. <title>  (blocker · Security)
- Local: `path/File.php:42-48`            ← only in "on source branch" mode
- Remote: [comment in PR](<diff link>) · [file at head](<blob link>)
<evidence (short code quote), why, suggested fix>

## Looks good
- **OOP PHP 8.2+:** …
- **WordPress:** …
- **Tests:** …
- **Security:** …
- **Performance:** …

## Not reviewed / limitations
<excluded generated files, assumptions such as an assumed target branch, CLI fallbacks used, and confirmation of switching back to the original branch>
```

If there are no findings, say so plainly and keep the "Looks good" section.

### Links

- **Web links: always**, for every finding. Pin them to the head SHA so they keep working if the branch moves.
- **Local `path:line` links: only in `on source branch` mode**, so the user can open the file locally and comment remotely with one click each. In `out of source branch` mode give web links only, because the local tree doesn't hold the PR's code.
- Generate the web links with the bundled script. It builds the per-line PR/MR diff anchor (where the human can add a review comment) and the blob link:

  ```
  python <skill-dir>/scripts/pr_links.py --host github|gitlab --web-url <PR/MR web URL> --sha <head-sha> --path <repo-relative path> --start <line> [--end <line>] [--in-diff]
  php <skill-dir>/scripts/pr_links.php   (same options, same output)
  ```

  `<skill-dir>` is this skill's base directory. Use the Python script if Python is installed (`python`, `python3` or `py`). If it isn't, or if the command fails before printing anything (on Windows, `python` may only be a Microsoft Store stub), use the PHP script. Every WordPress developer has the PHP CLI, so the PHP script is always available. Pick the interpreter once, on the first finding, and use it for the rest of the report. The script prints a `diff` link and a `blob` link. On GitHub the diff link opens the exact line. On GitLab it opens the file in the MR diff (a GitLab line anchor also needs the old-side line number), so name the line next to the link. A line comment is possible only on lines inside a diff hunk. When `in_diff` is false, the script prints only the blob link, and you note that a comment must go on the nearest changed line or on the PR as a whole.
