---
name: social-post
description: Prepare and schedule social posts for Savannah Explorers and The Orangi Collection on Facebook, Instagram, TikTok, YouTube and LinkedIn: right brand and hashtags, Tuesday blog, Thursday/Saturday photo/video posts, TikTok and YouTube Shorts, background music, composer steps.
---

# Social posts (Facebook, Instagram, TikTok, YouTube, LinkedIn)

Use when Roberto asks for social posts ("post Facebook", "post Instagram", "TikTok", "YouTube", "LinkedIn", "programma i post", blog of the week, photo/video post), or types /social-post.
Talk to Roberto in Italian; posts are in English.

Before every social session read the Project doc `claude/SOCIAL_PLAYBOOK.md` (account IDs, step-by-step procedures for Meta, TikTok, YouTube and LinkedIn, past mistakes — it is the detailed reference; this file is the short checklist). Calendar and status of every post: `claude/SOCIAL_FB_2026Q4.md` and the artifact "Calendario social Savannah Explorers" (link in that doc); post texts: `claude/SOCIAL_FOTO_POST_2026-10.md` — update them at the end.

## 1. Brand first (the most common mistake)

| Brand | What goes there | Hashtag |
|---|---|---|
| Savannah Explorers (FB + IG @savannahexplorers, TikTok @savannahexplorers, YouTube youtube.com/savannahexplorers = channel "Savannah Explorers - Tour Operator" @Savannahexplorers, ID UCgJqzK6k2rUOrVlgD7eCM8A; LinkedIn page SAVANNAH EXPLORERS LIMITED, linkedin.com/company/6229406) | blog, safaris, sightings, guests on safari, travel info (visa, insurance) | only #SavannahExplorers |
| The Orangi Collection (FB + IG @theorangicollection, TikTok @theorangicollection) | anything about the lodges: Kifaru, Marera, Orangi River, Arusha Explorers Lodge (including the hide and bush dinners) | only #TheOrangiCollection |

- Never cross-tag the two brands. Never use the separate "Serengeti Kifaru Tented Lodge" page.
- Before scheduling, check the active account: "Post to" in Meta; in TikTok `fetch('/passport/web/account/info/')` must return username `savannahexplorers` (the empty account @user4444800281661 is wrong); the channel in YouTube Studio.
- YouTube: the same Google account has several channels and Studio opens the last one used. Always open `studio.youtube.com/channel/UCgJqzK6k2rUOrVlgD7eCM8A/videos/upload?d=ud`; if it says "you don't have permission", Roberto must "Switch account" to the right channel. Never upload to "Roberto Safari Tanzania" (in Oct 2026 three Shorts went there by mistake).

## 2. Cadence

- Tuesday 10:00 EAT: Savannah Explorers English blog article (savannahexplorers.net/blog), Facebook only. Texts from Stefano (mypresslab) or written by Claude from the article. When Stefano sends IG/LinkedIn texts for an article (image post), use the article's cover image (og:image): read it in Chrome, open it in a tab, Roberto saves it with Ctrl+S to the Drive folder.
- Thursday 10:00 EAT: one photo/video post for Savannah Explorers and one for The Orangi Collection, FB + IG.
- Saturday 10:00 EAT: a second photo/video post for The Orangi Collection, FB + IG.
- Never two posts on the same day on the same brand's page: move the new post to a free day.
- TikTok and YouTube Shorts: the same vertical videos, at 18:00 EAT.
- LinkedIn: Stefano's video series and his article image posts, 10:00 EAT (same day as the FB/IG Reel). Use Stefano's **B2C (travellers) LinkedIn text**, not the trade one (Roberto's decision, 2 Nov 2026).
- Facebook links: without Meta One the Savannah Explorers page can put external links in only 2 posts per month (counted when the post is created). Plan the 2 blog-link posts at the start of the month; in other FB texts remove the URL and just mention the Savannah Explorers blog.
- Scheduling windows: Meta 20 minutes to 29 days ahead; TikTok about 10–25 days ahead (check the valid dates in its calendar). Beyond that, save as draft or note it in the calendar and tell Roberto.

## 3. Before proposing: already published?

- Check where each video/photo has already gone out: Meta → Published (scroll the list to the end, it loads in pieces), TikTok Studio → Posts, YouTube Studio → Content, LinkedIn → scheduled list.
- The same video can go on another platform, never twice on the same one.
- After a change of PC or of day (Chrome tabs are lost), re-check each platform's scheduled list before saying a post is done: in Nov 2026 a LinkedIn post was left half-done after switching PC.

## 4. Material

- Photos/videos come from the WhatsApp group "Marketing Team The Orangi Collection"; Roberto saves them to `H:\My Drive\Social\<Savannah Explorers | The Orangi Collection>\<folder>`. Stefano's videos come by WeTransfer (link expires in a few days): remind Roberto to download them at once.
- Other sources: Simone's lodge photos in `C:\Dropbox\Exchange\TheOrangiCollection\Photos\Simone`; BFG Studios material (2024) in `C:\Dropbox\000_Contracts\bfgstudios`; finished videos in `C:\Dropbox\Marketing Material\Instagram`.
- Look at every photo/video before writing (contact sheet, duration, orientation). Without the PC link, download from Drive with the Google Drive connector, one file at a time (max 10 MB) — playbook §6.
- Recognizable guests need Roberto's ok (guest consent). Third-party footage (e.g. a TV clip with its logo) needs the owner's permission.
- TikTok: no predation footage with visible meat or carcass (the lions and hyenas video got 0 views there, probably restricted). FB, IG and YouTube are fine.

## 5. Background music (Roberto and Elena, Dec 2026)

- **Our own videos and Reels** (lodges, wildlife, guests, game drives, group departures): always with background music.
- **Stefano's videos with voice-over: no added music.**
- Business accounts can use only royalty-free tracks or the platforms' commercial libraries, never popular songs (the audio gets removed or the post limited).
- Preferred method: put the track into the video file before uploading (ffmpeg: music under any natural sound, fade in/out, loudness about -14 LUFS), so the post can be scheduled with music on every platform. Royalty-free sources: YouTube Audio Library, Pixabay Music. Note track title and source in the calendar.
- Alternatives on the platform: Meta Reels composer → Edit → Audio (applies to Facebook); TikTok Studio → "Sounds". Instagram library music can only be added from the phone app when publishing (cannot be scheduled from the computer).

## 6. Texts

- Facebook: narrative prose, 3–5 hashtags. Instagram: short caption + hashtag block. TikTok: one or two lines + 5–6 hashtags. YouTube: title (+ " #Shorts ") + description = IG text + article link + the standard Savannah Explorers block (playbook §7) + hashtags.
- Nothing alarming for clients (malaria, mosquitoes, drowning stats, safety warnings).
- Location: if the exact park or lodge is not certain, ask Roberto or just write "Tanzania".
- Show Roberto all texts and dates and get his ok before scheduling.
- Typing in composers: real click in the field, check `document.activeElement`, type the body, then ctrl+End and the hashtags; if the hashtag suggester opens, close it by clicking an empty area (never Escape, which on YouTube Studio closes the whole upload); never use execCommand. Read the text back before scheduling.

## 7. Scheduling

Use Claude in Chrome (Claude uploads files ≤ 10 MB itself from `/mnt/user-data/uploads/social/`, after patching the file input as in playbook §6; larger videos can be re-encoded under 10 MB) or the built-in browser; Roberto selects files that are only on his PC. One tab per platform: never reuse the tab of a composer with a file uploaded until that post is scheduled (the upload is lost); close duplicate tabs. If screenshots time out, the Chrome window is in the background: keep working with `find`, page text and JS. After every upload check file name and duration.
- Meta (playbook §4, §6): same exact size for all carousel photos; vertical videos in the Reels composer (Instagram max 60 s); dates from the calendar first, then times, verify 10 / 0 / AM; "Schedule", never "Share now". Instagram-only post: untick the Facebook page in "Post to". Change a scheduled post: Scheduled → "…" → Manage post → Edit post, then reload the list to check.
- TikTok Studio (playbook §7): set "Schedule", date and time FIRST, then write the description (TikTok drops hashtags written before), re-read it, then "Schedule". Never click "Post now"; if the content check hangs, switch off "Content check lite". Scheduled TikTok posts cannot be edited.
- YouTube Studio (playbook §7): open the upload URL of the right channel; Shorts, "not made for kids", Visibility → Schedule, date typed in the picker (e.g. "24 Dec 2026"), 18:00, time zone (GMT+0300); wait until the upload is complete before leaving the tab.
- LinkedIn (playbook §7): "Add a video" / "Add a photo" → upload → text → clock icon → date from the calendar, time from the list, check "… East Africa Time" → Next → Schedule; stay on the page until "Post scheduled" / "Your upload is complete". Scheduled list: Start a post → clock icon → "View all scheduled posts".
- Permanent deletions (YouTube "Delete forever", etc.) are done by Roberto; Claude can set a wrong post to Private.
After scheduling, reload each platform's scheduled list (scroll to the end) and verify date, time, platform and brand of every post.

## 8. Close

Tell Roberto in Italian what is scheduled (brand, platform, date/time, title) and anything left open. Update the calendar doc and artifact, add any new mistake to `SOCIAL_PLAYBOOK.md` §5, and update Hub memo #36 (ext_key `social-fb-blog-2026q4`): via Agent API from the PC, or via the Hub Memo Board in Chrome (Edit → text in the Quill editor via `.ql-container.__quill.setText`, next step in `#m_next_title`, dates in `#m_due_date` / `#m_reminder_date`, Save).
