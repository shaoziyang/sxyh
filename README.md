# Sailing · Navigation

![License](https://img.shields.io/badge/license-MIT-lightgrey.svg) ![Version](https://img.shields.io/badge/version-v2.0.112-brightgreen.svg)

English | [简体中文](README_cn.md)

A lightweight, clean, ready-to-use multi-function web navigation page. **It runs from a single HTML file with no database**; its content is driven by five Markdown files. Even in file mode, almost all features work. Ideal for deploying on a **NAS, personal homepage, home server**, or any static hosting space — or simply double-click the file to open it locally.

- **Clean**: no external references, no ads, no backdoors, no telemetry.
- **Simple**: zero dependencies, zero configuration — open it in a browser and go, with no complicated setup.
- **Dual mode**: file mode (`file://`) uses embedded data; HTTP mode with the PHP API supports online saving.
- **Customizable**: data files can be modified or replaced to build a system tailored to your own habits.
- **Auto-save**: data is automatically persisted locally and can be imported or exported.

![](demo.webp)

## Project URLs

- [[github](https://img.shields.io/badge/github-black?logo=github)](https://github.com/shaoziyang/sxyh)  
  <https://github.com/shaoziyang/sxyh>
- [[gitee](https://img.shields.io/badge/gitee-red?logo=gitee)](https://gitee.com/shaoziyang/sxyh)  
  <https://gitee.com/shaoziyang/sxyh>

This project is a simplified and refactored version of the earlier "Sailing" system ([webnav2](https://github.com/shaoziyang/webnav2)), keeping the original project's philosophy of simplicity and practicality. Most of the code was written by WorkBuddy.

## Live Demos

Static page demos (no PHP):

- **github**: <https://shaoziyang.github.io/sxyh/>
- **cloudflare**: <https://sxyh.kdns.fr/>
- **netlify**: <https://sxyhnav.netlify.app/>

Full-featured demos (free shared hosting may be unstable):

- **lxi**: <https://sxyh.lxi.be/>
- **googiehost**: <https://mpy.cu.ma/sxyh/>
- **infinityfree**: <https://webnav.free.nf/sxyh/>

## Features

- **Holidays**: sorted by proximity, with the first card showing live hours, minutes and seconds; today's holiday displays "Today is xxx" in its title; the list updates automatically; double-click a holiday to add a to-do.
- **Daily Quote**: displays one quote per day, updated automatically; click "Another" to browse other quotes at random.
- **Bookmarks / Navigation**: grouped by category, click to open; supports custom hints and CSS styles, and relative URLs; optionally show "Most Visited" links at the top.
- **Keyboard navigation**: type a word or pinyin to focus matching bookmarks or search engines and scroll them into view.
- **Web Search**: multiple search engines grouped by category, ready to search directly, plus a mini search box for aggregated search engines.
- **Notes & To-do**: the 📝 button at the top right jumps to the quick note for jotting down text at any time; the to-do list supports due dates, recurring events, and event reminders.
- **Online editing**: click the emoji icon before a module title to edit its content, with both visual editing and source editing modes.
- **In-page editing**: edit navigation links directly in place.
- **Save locally**: save data to the local browser (`localStorage`), with "Export md" support.
- **Save to server**: in a PHP environment with a password configured, save directly online to the server.
- **Bookmark import**: the 🔖 button at the bottom converts a browser-exported bookmarks HTML file into md format.
- **Web server-level protection**: use `.htaccess` to block remote direct reading of md / json / sqlite and backup files under `data/`.
- **Access password**: in a PHP environment, set a password for the entire page so visitors must enter it to gain access, with a configurable validity period.
- **Command palette**: click the `⌘` button at the top right or use the shortcut to open the command palette; default shortcut **`Alt + K`**.
- **Data backup**: "Export data" packages all local data into a JSON file; "Import data" replaces local data with a JSON file and refreshes the page.
- **Personalization**: configure module/background transparency, display style, button style, light/dark theme, accent color, background, plus toggles for wallpaper, statistics and module visibility; settings are saved locally in the browser (`localStorage`).
- **Bing daily wallpaper**: optionally auto-fetch Bing's daily wallpaper as the page background. In HTTP mode you can enable automatic wallpaper saving, and 🖼️ at the top right opens the photo wall.
- **About box**: click the little boat bobbing with the waves at the top right of the "Navigation" module; features a soothing animated logo.
- **Chinese / English**: supports switching between Chinese and English display.
- **Single file**: in any environment, a single HTML file delivers almost all features.

## Directory Structure

```text
.
├── index.html        # Main page, with embedded CSS / JS / data
├── api.php           # Online read/write API (optional, requires PHP)
├── build.py          # Embeds data/*.md into index.html
├── .htaccess         # Apache access control: block direct reads of md / json / sqlite / backups
├── data/
│   ├── .htaccess     # Directory-level deny direct reads (double protection)
│   ├── holidays.md   # Holiday countdown data
│   ├── proverb.md    # Daily quote data
│   ├── nav.md        # Bookmarks / navigation data
│   ├── search.md     # Web search data
│   ├── todolist.md   # Notes & to-do list data
│   └── <SERVER_ID>_sxyh_visits.sqlite # Visit counts & wallpaper flag (generated at runtime by api.php)
└── image/
    ├── .htaccess     # Block script execution in this directory (images remain accessible)
    └── *.jpg         # Bing daily wallpapers (generated at runtime by api.php, one per day)
```

## How to Run

### Option 1: Open Directly (file mode)

Double-click `index.html`. This mode uses the data embedded at build time; after editing `data/*.md`, run `python3 build.py` to update the embedded data.

### Option 2: HTTP + PHP (Recommended)

Place `index.html`, `api.php` and `data/` together in a PHP-enabled site directory (Apache / Nginx + PHP-FPM both work), or use PHP's built-in server:

```bash
php -S 127.0.0.1:8000 -t /path/to/site
```

Visit `http://localhost:8000/`. The page reads the md files in real time; click the emoji icon before a module title to edit and save online.

- **Enable `.htaccess` for public deployments**: block remote reading of md / json / sqlite data under `data/`. See [Web server-level protection](#web-server-level-protection-block-direct-reads-of-md--json--sqlite).
- **Online saving is disabled by default**: `$PASSWORD_HASH` at the top of `api.php` is empty by default, so the editor only offers "Export md" and "Save locally" and cannot write files. First generate a hash with the `🔑` tool at the bottom of the page and fill it into `$PASSWORD_HASH` to enable online saving (see [Setting the Password](#setting-the-password)).
- If deployed on pure static hosting (no PHP), the page automatically hides the "Save to server" button.

## Data Configuration

The md data files live in `data/` as standard Markdown files and can be edited by any means. They share the following parsing rules:

1. Trim leading and trailing whitespace from each line first; **only lines starting with `-` or `*` are valid data**; all other lines (such as instructions or headings) are ignored.
2. Fields are separated by the delimiter `|`.
3. Optional fields may be omitted; a field containing CSS is applied as an inline style with the highest priority.
4. A URL is valid as long as it contains `/`; both absolute URLs like `https://…` and relative URLs like `./about.html`, `/docs/` are supported.

### `holidays.md` — Holidays

Format: `prefix  Name | Date | Hint | Style` (Hint and Style optional)

```text
- Test1|2026-12-01
* New Year's Day|2027-01-01||color:#dc2626;font-weight:600
* Valentine's Day|2027-02-14
* Labor Day|2027-05-01||color:#dc2626;font-weight:600
* National Day|2027-10-01||color:#dc2626;font-weight:600
- 2027 Spring Festival|2027-02-06|Lunar New Year|color:#dc2626;font-weight:600
```

- Prefix meaning: `*` means **repeats every year** (automatically rolls over to the next year once past); `-` means **counts down once** (no longer displayed once past).
- Dates support non-zero-padded notation: `2027-2-2`, `2027-02-2`, `2027-2-02` are all parsed.
- Only the most recent entry is kept for duplicate names; invalid dates (such as `2027-02-31`) are skipped.

### `proverb.md` — Daily Quote

Format: `prefix  Quote | Hint | Style` (Hint and Style optional)

```text
- A journey of a thousand miles begins with a single step
- What's past is prologue|All that has passed is a prologue|color:#FF2020
```

- Each day selects one quote in a **shuffled** order seeded by a hash of the date; it stays the same within a day and changes automatically the next day.
- The "🔀 Another" button jumps randomly to another quote without affecting the next day's automatic selection.

### `nav.md` — Bookmarks / Navigation

Format: `prefix  Name | URL | Hint | Style` (Hint and Style optional)

```text
- News| | |color:blue
  - Global Times|https://www.huanqiu.com/
  - ITHome|https://www.ithome.com/
```

- A line with only one field, or whose second field is not a URL, is a **category heading**; otherwise it is a link.
- A line with a lone `-` (no data after the symbol) forces the first URL after it onto a **new line**.
- The URL field supports multiple URLs separated by English commas (e.g. `Name|https://a.com,https://b.com`); clicking opens all URLs in new tabs in turn (subject to browser permission).

### `search.md` — Web Search

Format: `prefix  Name | URL | Hint | Input Style | Button Style` (Hint, Input Style, and Button Style optional)

```text
- General
  - bing|https://cn.bing.com/search?q=%1||color:#111
  - Baidu|https://www.baidu.com/s?wd=|Search keywords|border-color:#5070F0
```

- Category rules are the same as `nav.md`.
- `%1` in the URL represents the entered search query; if the URL does not contain `%1`, the query is appended to the end of the URL.


### `todolist.md` — Notes & To-do

Format: `prefix  Name | Due Date | Cycle (year/month/day/week, or y/m/w/d)` (Due Date and Cycle optional)

```text
- Organize bookmarks|2027-01-01
* Daily review|2027-01-01 19:00|day
- To-do item 1
```

- A leading `*` means the item rolls over automatically by its cycle after the due date; `-` means one-time; the due date and cycle may be omitted.
- Due dates support `YYYY-MM-DD` and `YYYY-MM-DD HH:mm` (the editor's date picker lets you choose date and time together; bare numbers are auto-padded with `-`/`:` and missing digits, e.g. `2021 12 2 9 10` → `2021-12-02 09:10:00`); cycles support year / month / day / week; cyclic items roll over automatically after due (whether completed or not), and without a due date they become non-cyclic events.
- Unfinished items approaching their deadline show a reminder bar at the top of the page (year/month/week cycles: within 24 hours; day cycle: within 8 hours; non-cyclic: within 24 hours); clicking the bar jumps directly to the "To-do List" card at the bottom. A completed recurring item automatically reverts to unfinished once the due time passes, reflecting the next cycle.
- Note content and to-dos are saved locally in the browser and can be exported/imported via the JSON backup in the settings panel.

## Online Editing & Password Protection

### Online Editing

Click the emoji icon before a module title to edit that module's content, with both visual editing (default) and source editing modes. Edited data can be **saved locally** or **exported as an md** file, and you can also **restore the data source** to clear local data.

When adding a link, clipboard content is automatically filled into the appropriate field.

In a PHP environment, data can be **saved to the server** once a password is configured.

### In-page Editing

For making a few quick changes to navigation links, use **in-page editing**. Click the button to the right of the "Navigation" title to enter in-page editing mode, where you can click the "+" after a category to add a link, click the "-" at a button's top-right corner to delete it, click a button to edit its URL, and drag buttons to reorder them or move them between categories. When finished, click ✅ to save or ❌ to cancel.

### Password Protection

`$PASSWORD_HASH` at the top of `api.php` is **empty by default**; when empty, all write operations are rejected (403) and the editor only offers "Export md" and "Save locally", so even if you forget to configure it after deployment, no one can tamper with your data online. Saving is enabled only after a password hash is filled in: passwords are verified with bcrypt, and incorrect ones return 403 without writing any file. The API only permits writing to the five whitelisted files: `holidays`, `proverb`, `nav`, `search`, `todolist`.

### Setting the Password

1. In HTTP mode, click the `🔑` icon at the bottom of the main page to open the password generation dialog;
2. Enter the password you want → click "Generate Hash" → copy the result;
3. Open `api.php` and replace the empty string in `$PASSWORD_HASH = '';` with the copied hash.

After saving and refreshing the page, the editor will let you enter the password and save online. The hash is irreversible, and the server never stores the plaintext password.

### API Security Hardening

For safe public deployment, `api.php` applies the following protections to the open write API:

- **Controlled reads**: accepts only the five whitelisted names `nav` / `search` / `proverb` / `holidays` / `todolist`; paths are built server-side and validated with `realpath` to stay inside `data/`, outputting plain text (`text/plain`) only.
- **Cross-site rejection**: `hit` / `save` / `savewallpaper` / `hash` verify `Origin` and `Referer`, allowing only same-origin requests; requests without these headers (e.g. curl, privacy browsers) are allowed to avoid false positives.
- **Rate limiting**: bucketed by IP + action; `get` 120/min, `hit` 60/min, `save` 20/min, `savewallpaper` 12/min, `hash` 20/min; returns 429 when exceeded.
- **URL whitelist**: only counts URLs that appear in `nav.md` / `search.md`; external URLs are silently ignored.
- **Wallpaper protection**: checks the date difference against the server date, saves at most one wallpaper per day, caps downloads at 12MB, verifies image magic bytes, and re-checks the domain after redirects (anti-SSRF), etc.
- **Access password**: when enabled, three consecutive wrong attempts lock that IP for **5 minutes**.

### Access Password (Full-page Protection)

The access password **shares** `$PASSWORD_HASH` with the save password and is **disabled by default**. When needed, to protect the whole page:

1. First set `$PASSWORD_HASH` using the steps above;
2. Open `api.php` and change `$ACCESS_ENABLED = false;` to `true`;
3. `$ACCESS_DAYS = 7;` is the password-free validity period after verification, configurable from **1–30** days.

Once enabled, opening the page in HTTP mode shows a full-screen verification dialog; enter the password (the same as the save password) to reveal the content. The 🚪 button at the top right forces a logout (shown only when the access password is enabled).

> Note: this is application-layer access control that protects the page and all data APIs (including `get`); to also prevent others from **directly downloading** files such as `data/*.md` and `sxyh_visits.sqlite` via the browser address bar or crawlers, enable the Web server-level rules in the next section. File mode is not affected by the access password.

### Web Server-level Protection (Block Direct Reads of md / json / sqlite)

Use `.htaccess` to deny access to files in `data/`; PHP reads and writes via **filesystem functions**, unaffected by the web server's HTTP access rules. The front-end `readSourceMd()` automatically chooses a channel: prefers `get` (retries once on failure) → falls back to direct reading of `data/*.md` (compatible with static hosting / older `api.php`) → **last successfully read server data** (`navPageHttpData` in `localStorage`, written on the first successful read) → finally falls back to the embedded data in `index.html`. The four files degrade independently, so a single failed request does not affect the others; when the API is temporarily unavailable, the data source badge shows "Last successfully read data".

**Apache**: simply place the three `.htaccess` files in their respective directories.

| File               | Purpose                                                                                                                                                                                                                            |
| ------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `.htaccess` (root) | Disable directory browsing; `RewriteRule ^data/ - [F,L]` blocks the entire `data/`; extension-based fallback denial of `md/json/sqlite/db/log/py/bak/txt` etc.; adds `nosniff` / `SAMEORIGIN` / `Referrer-Policy` response headers |
| `data/.htaccess`   | Directory-level `Require all denied` as double protection, still effective if root rules fail (compatible with Apache 2.2 / 2.4)                                                                                                   |
| `image/.htaccess`  | Block PHP/script execution in the image directory; images remain accessible                                                                                                                                                        |

Requirements: the site's main config has `AllowOverride All` (or at least `FileInfo` / `AuthConfig` / `Limit`) with `mod_rewrite` loaded (enabled by default on virtual hosts); also ensure **`data/` is writable by the PHP runtime user** (e.g. `chown www-data:www-data data && chmod 775 data`), otherwise online saving fails with "failed to write temporary file".

**Nginx** equivalent (`.htaccess` has no effect):

```nginx
location ~* ^/data/                                    { deny all; }
location ~* \.(md|markdown|json|sqlite|sqlite3|db|sql|log|bak|py|sh|ini|conf|txt)$ { deny all; }
location ~* (backup|~$)                                { deny all; }
```

**Boundaries & Degradation (Important)**:

- `php -S` built-in development server **does not read `.htaccess`**, so the rules will not take effect during local testing; use Apache / Nginx in production.
- When **pure static hosting (no PHP) also blocks direct reads of `data/`**, the page degrades to the build-time snapshot embedded in `index.html`: browsing works normally, but after changing `data/*.md` you must re-run `build.py` to update, and "Save locally" is only a temporary store in the browser's `localStorage` that is lost when browser data is cleared. If your static host needs live data, do not block `data/*.md`.
- These rules only prevent "remote direct reads" and do not replace the access password; once the access password is enabled, `get` also requires authorization (returns `401 needAuth` if unauthorized) and cannot be used to bypass full-page verification.


## Personalization

Click ⚙️ at the top right to open the settings panel, where you can adjust:

- **Display style**: six presets (Default / Pill / Square / Outline / Gradient / Raised) plus Transparent, Train, Car, and "🎲 Random" at the end (picks a random style each time you open).
- **Theme**: 🖥️ System (default, follows system light/dark), ☀️ Light, 🌙 Dark.
- **Accent color**: Cyan, Blue, Violet, Rose, Orange, Green, Sky, Indigo, Pink, Amber, Lime, Slate, plus "Random".
- **Transparency**: module background transparency, background image transparency (default 70).
- **Background**: Sea sky / Dawn / Forest / Blossom / Lake / Aurora / Sunset / Four Seasons / Bing wallpaper.
- **Appearance**: font size (Small / Medium / Large), layout density (Comfy / Compact).
- **Command palette shortcut**: Alt+K / Alt+C / Ctrl+Alt+P / Double Alt / Double Ctrl.
- **Save wallpaper to server**: shown only when the background is Bing wallpaper and `api.php` is available; when enabled, saves Bing's daily wallpaper to the server each day.
- **Module visibility**: toggles for Holidays, Daily Quote, Web Search, and Notes & To-do (all on by default; turning one off hides that module).
- **Other**: Show most visited, Track link clicks, **Link badges** (on by default; a colored first-character square before each name, automatically using and caching the site's `favicon` after a link is clicked).
- **Data handling**: Import data / Export data, Restore default settings; the 🔖 button at the bottom of the main page imports bookmarks and converts their format automatically.

All settings are auto-persisted via `localStorage` and survive a refresh (⚠️ persistence is not the same as permanent storage: each module can export its own md data file, and the whole set can be imported/exported as a JSON file).

![option](option.webp)


## Command Palette

Open the command palette via the **cyan four-leaf command icon** to the left of the ⚙️ gear at the top right, via the shortcut, or by typing `mlmb` / `cp` in keyboard navigation and pressing Enter.

- **Search & commands**: search bookmarks, search engines and commands (supports pinyin initials, e.g. `bj` matches the edit commands); built-in commands for theme, settings, the five editors, bookmark import, data import/export, language switching, expanding holidays, restoring defaults, jumping to notes, and more. ↑↓ to select, Enter to run, Esc to close.
- **Instant calculation**: type an expression (e.g. `sqrt(16)+2^3`, `pi*2`, `e^2`) to see the result instantly, Enter to copy; supports `+ - * / %`, `//`, `**`, `&|~^`, parentheses, hexadecimal and binary numbers, and functions such as `sqrt/abs/sin/cos/tan/asin/acos/atan/atan2/sinh/cosh/tanh/log/log2/log1p/ln/exp/round/floor/ceil/max/min/pow/cbrt/sign/trunc/expm1/hypot/random`, math constants `pi(π)`, `e`, `tau`, `phi`, `ln2`, `ln10`, `log2e`, `log10e`, `sqrt2`, `sqrt1_2`, case-insensitive, and pure constants can be evaluated directly.

![](command.webp)


## Keyboard Navigation

Without a mouse, simply type a word or pinyin to focus matching bookmarks, search engines or function buttons and scroll them into view (highlighted + focused).

- **Pinyin matching**: supports full pinyin or initials (including polyphonic characters), e.g. `xinwen` / `xw` → News, `hpty` → Hupu Sports, `migu` / `mg` → Migu, `bilibili` / `blbl` → Bilibili; embeds a 6,500-character pinyin table.
- **Quick function buttons**: type `mlmb` / `cp` to locate the **command palette button**, `sz` / `set` to locate the **settings button**; exact button aliases take priority and rank first, then press `Enter` to open the command palette or settings panel directly, and arrow keys continue moving through the remaining matches.
- **Key controls**: `↑` / `↓` / `←` / `→` move between matches, `Backspace` deletes a character to rematch, `Esc` clears the focus, `Enter` executes (opens a link, enters the search box, or opens the button's corresponding panel).


## Visit Statistics

- When clicking a navigation link with **Track link clicks** enabled:
  - In a PHP environment, an async request reports to `api.php?action=hit`, storing the count in `data/<SERVER_ID>_sxyh_visits.sqlite` — or `data/sxyh_visits.sqlite` when `$SERVER_ID` is unset. The API only accepts URLs whitelisted in `nav.md` / `search.md` and is rate-limited by IP (60/min).
  - The page reads the descending ranking from the `visits_total` table via `api.php?action=top`. To reduce server load, the ranking is fetched and refreshed **only on the first page load, when toggling "Show most visited", when restoring default settings, and after each successful click report**; no statistics requests are made while idle.
  - In other environments, records are saved to `localStorage`.
- Running `python3 build.py` reads the combined ranking from `sxyh_visits.sqlite` / `<SERVER_ID>_sxyh_visits.sqlite` and writes it into the embedded data; if you don't want it displayed, delete the sqlite file before running `python3 build.py`.

### Multi-server Statistics Merge

**Only enabled when `$SERVER_ID` is set in `api.php`** — with `$SERVER_ID` unset (single-machine default mode), `action=top` never scans or merges other databases. When `$SERVER_ID` is set and external sync software copies other servers' `sxyh_visits.sqlite` / `<SERVER_ID>_sxyh_visits.sqlite` files into the same `data/` directory, the backend consolidates them automatically on `api.php?action=top`.

### Local Loopback State Sharing

Browsers isolate `localStorage` by origin, so `http://localhost`, `http://127.0.0.1` and `http://[::1]` would otherwise keep separate to-do completions, local md overrides, notes, wallpaper settings and reminders. On loopback hosts only, the front end transparently syncs these keys through `api.php?action=localstate` (stored in the current server's `sxyh_visits.sqlite` / `<SERVER_ID>_sxyh_visits.sqlite`), using last-write-wins timestamps: startup pulls and merges remote state, and local writes/deletes are pushed asynchronously. Other domains and `file://` mode are unaffected.

### Multiple Local Machines Using `localhost`

`HTTP_HOST` alone cannot tell different physical computers apart when they all use `localhost`: with `$SERVER_ID` unset they all share `data/sxyh_visits.sqlite` (both visit counts and `local_state`), which would overwrite each other once `data/` is synced. Give each machine a unique `$SERVER_ID` at the top of its own `api.php`:

```php
$SERVER_ID = 'home-pc';    // on machine A -> data/home-pc_sxyh_visits.sqlite
$SERVER_ID = 'office-pc';  // on machine B -> data/office-pc_sxyh_visits.sqlite
```

Each machine then has its own visit database and its own `localstate` data — to-do completions, notes, settings and local overrides never leak between machines, while all loopback aliases on the **same** machine (`localhost` / `127.0.0.1` / `[::1]`) still share one database. Both servers remain separate sources in the multi-server statistics merge, so the combined ranking still adds them up. Leave `$SERVER_ID` empty for the default `sxyh_visits.sqlite`. Check the effective ID with `curl "http://localhost:8000/api.php?action=check"` (`serverId` field).


## Embedded Data

`index.html` embeds the data from `data/` by default. After modifying the md files you can rebuild the embedded data to build a system that best fits your own habits:

```bash
python3 build.py
```

The script reads `data/*.md`, writes it into the embedded data section of `index.html`, and updates the wallpaper info.


## License

MIT License.
