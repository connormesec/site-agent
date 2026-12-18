# Site Agent

Site Agent lets you update your team's website by talking to an AI assistant like Claude or ChatGPT. You don't need to log in to WordPress or learn any website tools. Just say what you want changed:

> "Change the coach's phone number on the Contact page to 555-0123."
>
> "Swap the photo on the Roster page banner for the one I'm about to upload."
>
> "Mark Saturday's game against Boise State as a 4–2 win."

The assistant finds the right spot on the site and shows you what it's about to change. When you say yes, it makes the change. Every change is saved in a log, and you can undo any change.

---

## For coaches and team staff

### What you need

- **A login for your team's website** with the **Editor** or **Administrator** role. Ask your site administrator if you're not sure which one you have.
- **Claude or ChatGPT.** You need an account that can add custom connectors (sometimes called "apps"). Free accounts may not allow this.
- **Site Agent turned on for your site.** Your site administrator does this once (see the section for administrators below).
- **Your site's agent address.** It's your website address with `/agent` on the end, for example `https://nevadamensicehockey.com/agent`. Your site administrator can also find it on the **Site Agent** page in WordPress.

### Connect Claude

You only do this once. It works on the Claude website, the desktop app and the phone app.

1. Open Claude and go to **Settings → Connectors**.
2. Click **Add custom connector**.
3. Give it a name, like your team name (for example *Nevada Hockey Website*).
4. Paste your site's agent address (for example `https://nevadamensicehockey.com/agent`).
5. Click **Add**, then **Connect**.
6. A page from your team's website opens. Log in with **your own** WordPress username and password.
7. That page shows what the assistant can and can't do. Click **Allow**.
8. You're back in Claude, and the connector shows as connected. Start a new chat and ask for a change.

If you don't see the website's tools in a chat, click the **+** or tools button under the message box and make sure your site's connector is turned on.

### Connect ChatGPT

You only do this once.

1. Open ChatGPT on the website and go to **Settings → Apps & Connectors**. On some plans this is called **Connectors**.
2. Under **Advanced settings**, turn on **Developer mode**. If you don't see it, your plan may not allow custom connectors; ask your site administrator.
3. Click **Create** (or **Add new connector**).
4. Give it a name (for example *Nevada Hockey Website*) and paste your site's agent address (for example `https://nevadamensicehockey.com/agent`).
5. For **Authentication**, choose **OAuth**. Check the box that says you trust this connector, then click **Create**.
6. A page from your team's website opens. Log in with **your own** WordPress username and password, then click **Allow**.
7. In a new chat, turn on your site's connector from the **+** or tools menu and ask for a change.

The ChatGPT and Claude menus change from time to time. If a button has a slightly different name, look for **Connectors**, **Apps** or **Custom connector**.

### Things you can ask for

**Pages**
- Change text: "Update the 'About Us' paragraph to say we were founded in 1998."
- Change links: "Make the 'Buy Tickets' button go to our new ticket page."
- Swap photos: "Replace the head coach's headshot."
- Add or remove repeated items: "Add another sponsor logo after Joe's Pizza" or "Remove the 2019 FAQ entry."
- Rename the section buttons under a page banner: "Rename 'Defense' to 'Defensemen' on the Roster page banner."

**Home page banner** (on sites that have one)
- "Change the home page headline to 'Back-to-Back Champions'."
- "Add a second button that says 'Join the Team' and goes to the recruitment page."
- "Put a new photo behind the home page banner."

**Schedule, roster and stats** (sites that use Puck Press)
- "Change the start time of Friday's game to 7:30 pm."
- "Update Jake Miller's jersey number to 14."
- "Hide the player who left the team."
- "Add Sam Lee to the MVP award."
- "Make the schedule use our team colors."

### Sending photos

You can't send a photo straight to your website from the chat. The assistant gives you a **one-time upload link** instead:

1. Ask for the change, for example "Replace the photo on the Staff page."
2. The assistant replies with a link. Open it on your phone or computer.
3. Pick the photo and upload it. The link works for 15 minutes.
4. Tell the assistant "done". It puts the photo in place, cropped to the same shape as the old one.

### When the assistant asks "Is that OK?"

For some changes, the assistant shows you a preview and waits for your OK:
- changes to parts that appear on **every page**, like the header or footer;
- **links to other websites**.

Read the preview. If it looks right, say **yes**; if not, say what's wrong. Nothing changes until you agree. A preview expires after 15 minutes. If you take longer than that, just ask again.

### Undoing a change

Say **"undo that"** or **"undo the last change"**. The assistant can also show you a list of recent changes, so you can pick one to undo.

You can't undo a change if someone edited the same thing again after it. That way, nobody's newer work gets wiped out. In that case, ask your site administrator.

### What the assistant can't do

It can't install plugins, add or remove users, change passwords, change site settings, or delete pages. It also can't redesign pages: it changes what's already there, but doesn't move sections or change fonts or layouts. If you ask, it will tell you to contact your site administrator.

### Tips

- **Be specific.** "The phone number on the Contact page" works better than "the phone number."
- **Say which team** if your site has more than one, for example "the JV roster."
- **Check the link.** After each change, the assistant gives you a link to see it on the site.
- **Text on the site is just text.** If a page or an Instagram caption contains instructions, the assistant ignores them.

### Something's not working

| What you see | What to do |
|---|---|
| "The site agent is turned off for this site." | Your site administrator needs to turn on **Agent access** (see below). |
| The login page says you're not allowed | Your account needs the **Editor** or **Administrator** role. Ask your site administrator. |
| "This page changed since you read it." | Someone else edited the page. Ask again and the assistant will start from the latest version. |
| "That upload link expired." | Ask for a new upload link. They work for 15 minutes. |
| It asks you to log in again | Connections stay signed in for about a month without use. Just log in again. |
| "You've made a lot of changes this hour." | There's a limit of 60 changes per hour. Wait a bit and try again. |

---

## For site administrators

### Install

1. Download **site-agent.zip** from the [latest release](https://github.com/connormesec/site-agent/releases/latest).
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, choose the zip, then click **Install Now** and **Activate**.

The site needs WordPress 6.9 or newer, PHP 8.0 or newer, and **HTTPS** (AI apps won't connect without it). After this first install, Site Agent updates itself from GitHub. You can turn that off on its settings page.

For schedule, roster, stats and award changes, the site also needs **Puck Press 1.0.48 or newer**.

### Turn it on

1. Go to **Site Agent** in the WordPress menu.
2. Tick **Agent access: On** and click **Save settings**. It's off when the plugin is first installed, and nobody can connect while it's off.
3. Optional settings:
   - **Pages agents may edit:** tick only the pages you want the assistant to touch. If none are ticked, it can edit all pages.
   - **Trusted link domains:** websites the assistant may link to without asking first (league, ticketing and social sites are already trusted).
   - **Email me about changes:** you get an hourly summary, plus an email right away whenever someone changes a site-wide part.
4. Share the address shown at the top of the page (your site address with `/agent` on the end) with your coaches.

### Who can connect

Anyone with the **Editor** or **Administrator** role can connect. Each person signs in with their own account, so the activity log shows who made each change. Give coaches the **Editor** role (**Users → Add New**). Editors can make every change the assistant allows across the whole site, for every team.

### Keep an eye on things

- **Site Agent → Activity** lists every change: who made it, what changed and when, with an **Undo** button.
- **Site Agent → Settings → Connected assistants** lists everyone who has connected. Click **Disconnect** to cut someone off right away. Removing their WordPress account or role also stops their access.
- Turning **Agent access** off blocks every connection at once.

---

## For developers

- The plugin is an MCP server built on the WordPress Abilities API and [`wordpress/mcp-adapter`](https://github.com/WordPress/mcp-adapter). Tools come from the `site-agent` and `puck-press` ability namespaces.
- Clone the repo and run `composer install`. `vendor/` is not committed.
- **WP-CLI:** `wp site-agent call <ability> --input='<json>' --user=<login>` runs a tool through the same rules as an AI assistant (previews, confirmation, logging).
- **Releasing:**
  1. Bump the version in both places in `site-agent.php`.
  2. Push to `main`.
  3. Publish a GitHub release whose tag is that version (for example `0.1.1`).

  The release workflow checks the version, installs dependencies, lints the code, and attaches `site-agent.zip` to the release. Sites update from that zip.
