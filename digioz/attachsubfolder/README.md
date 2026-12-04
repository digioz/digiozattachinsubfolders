# Attachment Subfolder Storage Extension

This phpBB extension stores attachment files in subfolders of the upload directory instead of one huge flat folder.
Two layouts are supported:

| Mode | Layout | Example |
|---|---|---|
| `hash` (default) | first 4 characters of the MD5 of the physical filename | `files/3f/a2/2_0123abcd...` |
| `date` | the attachment's upload date, using a PHP `date()` format | `files/2015/January/5/2_0123abcd...` |

The default date format `Y/F/j` (year / full English month name / day without leading zero) is the layout written by the
phpBB 3.0 "Attachment storage MOD", so a board upgraded from 3.0 with that MOD keeps its existing folders.

## Features

- New uploads are moved into their subfolder when the post or private message is submitted (thumbnail included)
- The subfolder path is stored in `physical_filename`, so downloads and thumbnails are served from the right place
- Downloads of rows that still hold a bare filename are resolved (upload root, date folder ±1 day, hash folder, or another
  row pointing at the same file, e.g. from "copy topic") and the row is corrected on the fly
- Deleting attachments also deletes files and thumbnails stored in subfolders and keeps the board's file statistics right
- Console command to move/index all existing attachments in batches
- Compatible with phpBB 3.3.15+

## Installation

1. Copy the extension files to `ext/digioz/attachsubfolder/`
2. Go to ACP > Customise > Manage extensions and enable "Attachment Subfolder Storage"
3. Choose the mode (default `hash`). For date folders:
   ```
   php bin/phpbbcli.php config:set attachsubfolder_mode date
   php bin/phpbbcli.php config:set attachsubfolder_date_format "Y/F/j"     # optional; e.g. "Y/m/d" for 2015/01/05
   ```
   A format that yields an unsafe path (empty, absolute, containing `:`, `.` or `..` segments) falls back to `Y/F/j`.
4. Move/index existing attachments with the console command below (dry run first)

Enabling the extension does not move any files. Moving hundreds of thousands of files does not fit in the web request that
enables an extension, so this is done by the console command.

## Console command: `attachsubfolder:move`

```
cd /path/to/phpbb
php bin/phpbbcli.php attachsubfolder:move --dry-run      # report only
php bin/phpbbcli.php attachsubfolder:move                # apply
php bin/phpbbcli.php attachsubfolder:move --scan         # also search the whole upload directory for files not found
```

Options: `--dry-run`, `--scan`, `--batch=<rows>` (default 1000), `-v` (one line per file).

For every posted/sent attachment (`is_orphan = 0`) whose `physical_filename` has no folder yet:

| Where the file is | Action |
|---|---|
| Upload root | Moved (with `thumb_` file) into the subfolder for the current mode; `physical_filename` updated |
| Date folder for its `filetime` (or ±1 day) or its hash folder | `physical_filename` updated to that path; nothing moved |
| Anywhere else below the upload directory | Found and recorded only with `--scan` (one directory walk) |
| Nowhere | Counted as "not found" and listed in `store/attachsubfolder_unresolved.txt` |

Pending uploads (orphans) are never touched, so posts being written while the command runs are not affected. The command is safe
to re-run: rows that already contain a folder are skipped. For a large board, run it in `screen`/`tmux` and give PHP enough memory
(`php -d memory_limit=1024M bin/phpbbcli.php ...`).

## Known limitations

- phpBB core reads image dimensions for ACP > Attachment settings > "Image link dimensions" from the upload root. If that
  setting is non-zero, images stored in subfolders are shown as download links instead of inline. Set it to 0 x 0.
- The core `thumbnail:generate` / `thumbnail:delete` console commands assume files in the upload root.

## Upgrading from 1.0.0

- The `attachsubfolder_mode` (`hash`) and `attachsubfolder_date_format` settings are added by a migration; hash mode behaves as before.
- 1.0.0 moved existing files into hash folders when enabled without updating `physical_filename`. Run
  `attachsubfolder:move` once: it finds those files in their hash folders and records the paths.
- Fixed: submitting a post moved other users' pending uploads out of the upload root (their attachments were then dropped);
  private message attachments (`topic_id = 0`) could be re-linked to forum posts; subfolder files were not deleted.

## Compatibility

- phpBB 3.3.15+
- PHP 7.1+

## License

GPL-2.0-only
