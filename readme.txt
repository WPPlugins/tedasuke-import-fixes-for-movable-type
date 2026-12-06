=== Tedasuke Import Fixes for Movable Type ===
Contributors: tedasuke
Tags: movable type, import, migration, 移行, インポート
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Restores the tags and paragraphs the Movable Type and TypePad Importer drops, redirects old entry URLs and finds posts using the old server's images.

== Description ==

Movable Type and TypePad Importer でインポートすると失われるタグと段落を元に戻し、古い記事の URL を新しい投稿へリダイレクトし、古いサーバーの画像を使っている投稿を見つけるプラグインです。日本語の説明は、この説明の下のほうの「日本語での説明」にあります。

This plugin is for sites that have moved a Movable Type blog to WordPress with the Movable Type and TypePad Importer. It does four things after the import. The screen is under Tools → Movable Type Import Fixes.

**1. Restores the tags.** The importer does not read the tags (the TAGS: line) of the export file. It makes tags from the meta keywords (the KEYWORDS: section) instead, so a blog that used tags loses all of them and gets its keywords as tags. Upload the same mt-export.txt again on the "Tags and paragraphs" tab. Each entry is matched with its post by date, basename and title. Then the tags made from the keywords are removed from the post, and the entry's tags are added. Tags you added by hand after the import are kept, unless they have the same name as one of the entry's keywords. You check the changes in a preview before anything is changed (the screen lists up to 500 posts).

Movable Type also exports private tags (names starting with @, such as @draft). WordPress has no private tags, so they would be shown to visitors. They are left out unless you check "Also add Movable Type's private tags" before you upload the file.

**2. Restores the paragraphs of entries written with Convert Line Breaks.** The importer trims every line of the body and drops the empty lines. Entries written with Movable Type's text format "Convert Line Breaks" separate paragraphs with empty lines, so after the import all their paragraphs run together, and the indentation (for example in `<pre>`) is lost. From the same upload, the text of the export file is put back (with its empty lines and indentation, and the body lines the importer dropped because they looked like export fields, such as a line starting with "URL:"), but only for posts whose content is still exactly what the importer made from the entry. Posts you edited after the import are left alone. The preview shows how many entries use Convert Line Breaks, how many posts will change, and some of them before and after. The text from before the change is kept for each post, and you can put it back, one post at a time or all at once. Entries in other text formats are not changed; the preview only counts the ones that also lost empty lines or indentation.

**3. Redirects old entry URLs to the new posts.** When someone opens the URL of an entry on the old blog, such as /2010/05/moving-notice.html, and WordPress has no page there, the visitor is sent to the post with a permanent (301) redirect. The post is found by its slug (the basename the importer saved) and its year and month. Only requests that would show "not found" are looked at, so the rest of the site is not affected.

**4. Finds the posts that still use images on the old server.** The importer copies the text of each entry as it is. Images inserted with Movable Type stay in a wrapper (form class="mt-enclosure") and still point at the old server, often at a thumbnail in assets_c/. When the old server is turned off, they will no longer be shown. The "Images left on the old server" tab counts the wrappers, the images and the links to the old server for each post, so you know what to move before you turn the old server off. It does not change any post.

= What has been tested =

* We read the code of the Movable Type and TypePad Importer 0.6.4, imported sample export files with it, and tested this plugin on the posts it created (WordPress 7.1.5, PHP 8.5, MariaDB).
* Export files in UTF-8, Shift_JIS and EUC-JP are read (old Japanese Movable Type blogs were often in Shift_JIS or EUC-JP).
* Tested cases include tags in double quotes, tags that contain commas, two entries with the same basename on different dates, and keywords on several lines.
* For the paragraphs: entries in Convert Line Breaks (CONVERT BREAKS: `__default__` and 1) with an extended body, `<pre>` with indentation and a line with only "0", entries in other formats (left alone), a post edited after the import (left alone), a post changed between the preview and Apply (skipped), running it twice (nothing to do the second time), and undo.

= What it does not do =

* It does not import posts. Import them with the Movable Type and TypePad Importer first.
* Redirects work only for requests that reach this WordPress site. If the old blog was on another domain or subdomain, point that domain at this site first.
* Old URLs with the entry number (such as archives/000123.html, used by older versions of Movable Type) cannot be redirected, because the export file has no entry numbers. Category and monthly archives and feeds are not redirected either.
* It does not move images. It only counts them, post by post.
* It changes the body only for entries written with Convert Line Breaks, and only to put back the empty lines and indentation. Entries in other text formats (such as rich text, Markdown or "None") and the excerpts are not changed.

= 日本語での説明 =

Movable Type から WordPress への移行で使うプラグインです。WordPress の公式のインポーター(WordPress.org のプラグイン「Movable Type and TypePad Importer」。日本語の画面のプラグイン一覧では「Movable Type・TypePad インポートツール」)でブログをインポート(取り込み)したあとに残る、次の 4 つの問題を扱います。画面は「ツール」→「Movable Type インポートの修正(Movable Type Import Fixes)」にあります(画面の日本語訳は準備中です。配られるまでは英語で出ます)。

**1. タグを元に戻します。** Movable Type and TypePad Importer は、エクスポートしたファイル(mt-export.txt)のタグ(TAGS: の行)を読みません。代わりにメタキーワード(KEYWORDS: の欄)をタグにするので、タグを使っていたブログでは、タグが一つも入らず、キーワードがタグとして付いてしまいます。「タグと段落(Tags and paragraphs)」のタブで、取り込みに使ったのと同じ mt-export.txt をもう一度アップロードしてください。Movable Type の記事ごとに、取り込みでできた投稿を日付・ベースネーム・タイトルで探し、キーワードから作られたタグを外して、元の記事のタグを付けます。取り込みのあとで手で付けたタグは残ります(その記事のキーワードと同じ名前のものを除きます)。何が変わるかは、変える前にプレビューで確かめられます。

Movable Type の非公開のタグ(@draft のように @ で始まるもの)は、WordPress では訪問者に見えてしまうため、既定では付けません。付けるときは、アップロードの前に選んでください。

**2. 「改行を変換」で書いた記事の段落を戻します。** インポーターは、本文の各行の前後の空白を落とし、空の行も捨てます。Movable Type のテキストフォーマット「改行を変換」で書いた記事は空の行で段落を分けているので、取り込むと段落がすべてつながり、`<pre>` などの字下げも消えます。同じアップロードで、空の行と字下げのある元の本文に戻します。見出しのように見えたために落とされた本文の行(「URL:」で始まる行など)も戻ります。戻すのは、投稿の本文が、インポーターがその記事から作ったものとそっくり同じ(取り込みのあとで直していない)投稿だけです。プレビューで、「改行を変換」の記事の数、変わる投稿の数、いくつかの投稿の前と後を確かめられます。変える前の本文は投稿ごとに残るので、1 件ずつでも、まとめてでも元に戻せます(段落を戻したあとに手で直した投稿は、直した分が消えないように元に戻しません)。本文を変えるのは unfiltered_html の権限がある人だけです(無い人が保存すると、埋め込みの動画などが消えて戻せなくなるため)。変えた投稿の更新日は、その日の日付になります(ピンバックは送りません)。投稿を更新するたびにメールや SNS への投稿、検索エンジンへの通知をするプラグインを使っているなら、止めてから実行してください。ほかのテキストフォーマットの記事は変えず、空の行や字下げが落ちた記事の数を知らせるだけです。

**3. 古い記事の URL から、新しい投稿へリダイレクト(転送)します。** 古いブログの記事の URL(例: /2010/05/moving-notice.html)が開かれ、WordPress にそのページがないときは、対応する投稿へ 301 リダイレクト(恒久的な転送)します。投稿は、スラッグ(取り込みで保存されたベースネーム)と年・月で探します。「見つかりません」になるはずのリクエストだけを見るので、ほかのページには影響しません。転送は、古い URL へのリクエストがこの WordPress に届く場合(同じドメインに移した場合など)だけ動きます。

**4. 古いサーバーの画像を使っている投稿を一覧にします。** 取り込みは、記事の本文をそのまま写します。Movable Type で挿入した画像は、囲み(form class="mt-enclosure")に入ったまま、古いサーバーの画像(多くは assets_c/ にある縮小版)を指したままです。古いサーバーを止めると、これらの画像は表示されなくなります。「古いサーバーに残った画像(Images left on the old server)」のタブで、投稿ごとに数を確かめられます。投稿は変えません。

**確かめたこと**

* Movable Type and TypePad Importer 0.6.4 のコードを読み、見本のエクスポートファイルを実際に取り込んでから、できた投稿でこのプラグインを試しました(WordPress 7.1.5、PHP 8.5、MariaDB)。
* UTF-8・Shift_JIS・EUC-JP のエクスポートファイルを読めます(古い日本語の Movable Type のブログは、Shift_JIS や EUC-JP のことが多いため)。
* 次の場合も試しました: 二重引用符で囲んだタグ、カンマを含むタグ、ベースネームが同じで日付が違う 2 つの記事、複数の行にわたるキーワード。

**できないこと・気をつけること**

* 記事の取り込みはしません。先に Movable Type and TypePad Importer で取り込んでください。
* タグを変える前に、データベースのバックアップを取ってください。元に戻すボタンはありません(変えた投稿ごとに、足したタグと外したタグの記録は残ります)。
* アップロードしたファイルは、プレビューを作るために一度読むだけで、サイトには保存しません。
* 記事の番号を使った古い URL(古い版の Movable Type の archives/000123.html など)は、エクスポートファイルに記事の番号がないため、転送できません。カテゴリー・月別のアーカイブやフィードも転送しません。
* 画像は移しません。使っている投稿と数を一覧にするだけです。
* 本文を変えるのは「改行を変換」で書いた記事だけで、空の行と字下げを戻すことだけです。ほかのテキストフォーマット(リッチテキスト・Markdown・「なし」など)の記事と、概要は変えません。
* プラグインを削除すると、設定・転送の記録・投稿ごとの記録・段落を元に戻すために残した本文・まだ適用していないプレビューが消えます。タグと投稿の本文はそのまま残ります。

== Installation ==

1. Import the blog with the Movable Type and TypePad Importer (Tools → Import → Movable Type and TypePad).
2. Install and activate this plugin.
3. Open Tools → Movable Type Import Fixes.
4. Make a backup of the database. Then, on the "Tags and paragraphs" tab, upload the same mt-export.txt you imported, check the preview, choose what to fix and press Apply. Up to 200 posts (tags) or 50 posts (paragraphs) are changed at a time; press the button again until all are done.
5. On the Old URLs tab, check the form of your old entry URLs and save. Redirects are on from the start.
6. On the "Images left on the old server" tab, enter the address of the old blog to see which posts still use images on the old server.

== Frequently Asked Questions ==

= Is the export file saved on my site? =

No. The file is read once to make the preview and is not saved. The preview (which post gets which tags) is kept for one day for the user who uploaded the file, or until it is applied or discarded.

= Which posts are matched with an entry? =

Only posts whose date and time are the same as the entry's DATE are looked at. Among them, the post whose slug is the entry's BASENAME is used. If there is none, the post with the same title is used (this is how the importer itself checks for posts that already exist), and then a post whose slug is the BASENAME with "-2" and so on added by WordPress. Entries that match no post, or more than one, are listed and left alone.

= Which tags are removed? =

Only tags whose names are the same as the keywords of the entry (split at commas, the way the importer made them), and only when they are not also in the entry's tags. Other tags stay.

= What happens to Movable Type's private tags? =

Movable Type also exports private tags (names starting with @, such as @draft). WordPress has no private tags, so they would be shown to visitors. They are left out unless you check "Also add Movable Type's private tags" before you upload the file.

= Can I undo the paragraph changes? =

Yes. The text from before the change is kept for each post (in the post meta _tdkmt_body_before). The "Tags and paragraphs" tab lists these posts with a button to put the text back, one post at a time or all at once. A post you changed after the paragraphs were put back is not put back, so that your changes are not lost; it is marked in the list, and you can choose to keep it as it is. When you delete the plugin, this kept text is removed too.

= Who can put back the paragraphs? =

A user who can manage options and who has the unfiltered_html capability. Without that capability (for example a site administrator in a multisite network, or a site with DISALLOW_UNFILTERED_HTML), WordPress filters the content when it is saved and would remove embedded videos, scripts and similar parts, so the plugin does not change the content. The last modified date of the changed posts becomes the day you apply the change. Pingbacks and enclosure checks are not scheduled for the changed posts. Other plugins that act each time a post is updated (for example sending e-mail to subscribers, posting to social media or notifying search engines) still run for every changed post, so pause them before you apply the change.

= Why are some posts not given their paragraphs back? =

A post is changed only when its content is exactly what the importer made from the entry. If you or another plugin changed the post after the import, or the entry was written in another text format, it is left alone. Entries with a line longer than about 8,000 bytes, or with a carriage return alone in the middle of a line, are also left alone, because the importer reads them in a way this plugin does not copy. The preview shows how many posts were left alone.

= Can I undo the tag changes? =

Each changed post keeps a record of the tags added and removed (in the post meta _tdkmt_tag_fix), but there is no undo button. Make a backup of the database before you apply the changes.

= The old URLs had hyphens, but the slugs have underscores. =

Movable Type usually makes basenames with underscores and, with its default archive setting, writes them with hyphens in the URL (such as /2010/05/moving-notice.html). The importer saved the basename with the underscores. "Try both" (the default) looks for both forms.

= What if the old blog was in a folder, such as /blog/? =

Enter the folder (such as blog) in "Folder of the old blog" on the Old URLs tab. If the old blog was at the top of the domain, leave it empty. The old URLs must reach WordPress, though: if the site address (Settings → General) is in a folder such as /wp/, requests for /2010/05/… do not reach WordPress and are not redirected.

= What happens to my settings when I delete the plugin? =

The settings, the redirect count and the list of recent redirects, the records on the posts (_tdkmt_tag_fix), the text kept to undo the paragraph changes (_tdkmt_body_before) and any preview not yet applied are removed. The tags and the post content are left as they are. The redirects stop when the plugin is deactivated.

== Screenshots ==

1. The preview on the "Tags and paragraphs" tab: the tags of each post before and after, and the text of entries written with Convert Line Breaks before and after.
2. The "Old URLs" tab: the settings of the 301 redirects and the most recent redirects.
3. The "Images left on the old server" tab: the posts that still use images on the old server.

== Changelog ==

= 1.0.0 =
* First release.
