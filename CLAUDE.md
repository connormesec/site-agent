# CLAUDE.md

Guidance for Claude Code when working in this repository.

## What this is

Site Agent is a WordPress plugin that lets team staff change their site by talking to Claude or ChatGPT. It exposes an MCP endpoint at `/agent` with OAuth sign-in, shows each change before it is made, logs every change and can undo it. See README.md for how staff connect.

Code lives in `site-agent.php` and `includes/` (auth, OAuth, policy, scope, audit log, content adapters, uploads, updater). Composer dependencies are installed at release time.

## Releases

`.github/workflows/release.yml` builds `site-agent.zip` (with `vendor/`) when a GitHub release is published, after checking that the version in `site-agent.php` matches the tag. `includes/class-site-agent-updater.php` installs that zip and **opts the plugin into WordPress auto-updates**, so a published release reaches every site with Site Agent without anyone clicking Update. Only Connor publishes releases.

## Security notes

This plugin can edit live sites on someone's behalf, so treat changes to auth, OAuth, policy and scope code as high risk. Keep application passwords off by default, keep every write logged and undoable, and never widen what a token can do without Connor's yes.

## Ownership and where this runs

- **Owner:** Connor Mesec. This repo on GitHub is the single source of truth. Work from a clone of `connormesec/site-agent`, not from a copy on one computer.
- **System map:** SYSTEMS.md (kept privately, not in this public repo) says which repo or AWS service owns each part of the hockey sites. Check it before changing code that talks to another service.
- **Live sites:** all client sites run on one Hostinger hosting account. See the Sites tab of the Website Clients sheet for the list.
- **Approval rule:** never change a live website, publish a release, push a tag or merge to `main` without Connor's yes. Open a pull request instead.
- **Secrets:** this repo is public. Never commit keys, passwords, tokens or `.env` files. API keys live in WordPress options on each site or in AWS, never in code.
