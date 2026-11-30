<?php
namespace digioz\attachsubfolder\event;

use digioz\attachsubfolder\service\path_resolver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class main_listener implements EventSubscriberInterface
{
    /** @var \phpbb\db\driver\driver_interface */
    protected $db;

    /** @var path_resolver */
    protected $resolver;

    public function __construct(\phpbb\db\driver\driver_interface $db, path_resolver $resolver)
    {
        $this->db = $db;
        $this->resolver = $resolver;
    }

    public static function getSubscribedEvents()
    {
        return [
            'core.submit_post_end' => 'on_submit_post_end',
            'core.submit_pm_after' => 'on_submit_pm_after',
            'core.download_file_send_to_browser_before' => 'on_download_file_send_to_browser_before',
            'core.delete_attachments_before' => 'on_delete_attachments_before',
            'core.delete_attachments_from_filesystem_after' => 'on_delete_attachments_from_filesystem_after',
        ];
    }

    public function on_submit_post_end($event)
    {
        $this->organize_attachments($event['data']);
        $this->relink_post_attachments();
    }

    public function on_submit_pm_after($event)
    {
        $this->organize_attachments($event['data']);
    }

    /**
     * download/file.php strips physical_filename to its basename before this event, so restore the stored
     * subfolder path. Handles thumbnails by prefixing the basename and disabling later processing.
     */
    public function on_download_file_send_to_browser_before($event)
    {
        if (empty($event['attachment']) || !is_array($event['attachment'])) {
            return;
        }

        $attach_id = !empty($event['attach_id'])
            ? (int) $event['attach_id']
            : (int) ($event['attachment']['attach_id'] ?? 0);

        if ($attach_id <= 0) {
            return;
        }

        $sql = 'SELECT physical_filename, filetime FROM ' . ATTACHMENTS_TABLE . ' WHERE attach_id = ' . $attach_id;
        $result = $this->db->sql_query($sql);
        $row = $this->db->sql_fetchrow($result);
        $this->db->sql_freeresult($result);

        if (!$row || empty($row['physical_filename'])) {
            return;
        }

        $physical = $row['physical_filename'];

        // Bare name that isn't in the upload root: legacy date folder, or a copied topic row. Self-heal the row.
        if (strpos($physical, '/') === false && !is_file($this->resolver->get_upload_dir() . $physical)) {
            $found = $this->resolver->find_existing($physical, $row['filetime']);
            if ($found === null) {
                $found = $this->resolver->find_path_by_basename($physical);
            }

            if ($found !== null && $found !== $physical) {
                // Persist only once the thumbnail sits beside the file; otherwise serve this request from $found
                if ($this->resolver->adopt_thumbnail($found)) {
                    $this->db->sql_query('UPDATE ' . ATTACHMENTS_TABLE . "
                        SET physical_filename = '" . $this->db->sql_escape($found) . "'
                        WHERE attach_id = " . $attach_id);
                }
                $physical = $found;
            }
        }

        if (strpos($physical, '/') !== false) {
            if (!empty($event['thumbnail'])) {
                $thumb = dirname($physical) . '/thumb_' . basename($physical);
                $upload_dir = $this->resolver->get_upload_dir();
                if (!is_file($upload_dir . $thumb) && is_file($upload_dir . 'thumb_' . basename($physical))) {
                    // Thumbnail is still in the upload root: let phpBB serve it from there
                    return;
                }
                $physical = $thumb;
                $event['thumbnail'] = false;
            }

            $attachment = $event['attachment'];
            $attachment['physical_filename'] = $physical;
            $event['attachment'] = $attachment;
        }
    }

    /**
     * The rows still exist here. Rewrite bare names that are not in the upload root (legacy rows or copied-topic
     * rows not yet indexed) to their subfolder path, so the filesystem cleanup below can remove them.
     */
    public function on_delete_attachments_before($event)
    {
        $physical = $event['physical'];
        if (empty($physical) || !is_array($physical)) {
            return;
        }

        $upload_dir = $this->resolver->get_upload_dir();
        $bare = [];
        foreach ($physical as $file) {
            $name = $file['filename'] ?? '';
            if ($name !== '' && strpos($name, '/') === false && !is_file($upload_dir . $name)) {
                $bare[$name] = true;
            }
        }

        if (!$bare) {
            return;
        }

        $sql = 'SELECT physical_filename, MAX(filetime) AS filetime
            FROM ' . ATTACHMENTS_TABLE . '
            WHERE ' . $this->db->sql_in_set('physical_filename', array_keys($bare)) . '
            GROUP BY physical_filename';
        $result = $this->db->sql_query($sql);
        $resolved = [];
        while ($row = $this->db->sql_fetchrow($result)) {
            $name = $row['physical_filename'];
            $found = $this->resolver->find_existing($name, $row['filetime']);
            if ($found === null) {
                $found = $this->resolver->find_path_by_basename($name);
            }
            if ($found !== null && $found !== $name) {
                $resolved[$name] = $found;
            }
        }
        $this->db->sql_freeresult($result);

        if (!$resolved) {
            return;
        }

        foreach ($physical as $i => $file) {
            if (isset($resolved[$file['filename']])) {
                $physical[$i]['filename'] = $resolved[$file['filename']];
            }
        }
        $event['physical'] = $physical;
    }

    /**
     * phpBB only deletes files from the upload root (it uses the basename), so remove files stored in
     * subfolders here and correct the board's file count/size statistics.
     */
    public function on_delete_attachments_from_filesystem_after($event)
    {
        $physical = $event['physical'];
        if (empty($physical) || !is_array($physical)) {
            return;
        }

        $upload_dir = $this->resolver->get_upload_dir();
        $space_removed = (int) $event['space_removed'];
        $files_removed = (int) $event['files_removed'];

        foreach ($physical as $file) {
            $path = $file['filename'] ?? '';
            if (strpos($path, '/') === false || strpos($path, '..') !== false) {
                continue;
            }

            // Another row still uses this file; copied-topic rows may store only the basename.
            // The deleted rows are already gone from the table when this event fires.
            $sql = 'SELECT COUNT(attach_id) AS num_entries
                FROM ' . ATTACHMENTS_TABLE . "
                WHERE physical_filename = '" . $this->db->sql_escape($path) . "'
                    OR physical_filename = '" . $this->db->sql_escape(basename($path)) . "'";
            $result = $this->db->sql_query($sql);
            $num_entries = (int) $this->db->sql_fetchfield('num_entries');
            $this->db->sql_freeresult($result);

            if ($num_entries > 0) {
                continue;
            }

            if (is_file($upload_dir . $path) && @unlink($upload_dir . $path) && empty($file['is_orphan'])) {
                $space_removed += (int) $file['filesize'];
                $files_removed++;
            }

            if (!empty($file['thumbnail'])) {
                $thumb = $upload_dir . dirname($path) . '/thumb_' . basename($path);
                if (is_file($thumb)) {
                    @unlink($thumb);
                }
            }
        }

        $event['space_removed'] = $space_removed;
        $event['files_removed'] = $files_removed;
    }

    /**
     * Move the files of the attachments that were just submitted with this post/PM. Only these rows are
     * touched, so other users' pending (orphan) uploads stay in the upload root where phpBB expects them.
     */
    private function organize_attachments($data)
    {
        if (empty($data['attachment_data']) || !is_array($data['attachment_data'])) {
            return;
        }

        $attach_ids = [];
        foreach ($data['attachment_data'] as $attach_row) {
            if (!empty($attach_row['attach_id'])) {
                $attach_ids[] = (int) $attach_row['attach_id'];
            }
        }

        if (!$attach_ids) {
            return;
        }

        $sql = 'SELECT attach_id, physical_filename, filetime
            FROM ' . ATTACHMENTS_TABLE . '
            WHERE ' . $this->db->sql_in_set('attach_id', array_unique($attach_ids)) . '
                AND is_orphan = 0';
        $result = $this->db->sql_query($sql);
        $rows = $this->db->sql_fetchrowset($result);
        $this->db->sql_freeresult($result);

        foreach ($rows as $row) {
            $new_path = $this->resolver->move_from_root($row['physical_filename'], $row['filetime']);
            if ($new_path !== null) {
                $this->resolver->update_physical_filename($row['physical_filename'], $new_path);
            }
        }
    }

    /**
     * Re-attach post attachments that ended up without a post/topic id. Private message attachments
     * (in_message = 1) always have topic_id = 0 and must not be touched.
     */
    private function relink_post_attachments()
    {
        $sql = 'SELECT a.attach_id, a.poster_id, a.filetime
            FROM ' . ATTACHMENTS_TABLE . ' a
            WHERE (a.post_msg_id = 0 OR a.topic_id = 0) AND a.is_orphan = 0 AND a.in_message = 0';
        $result = $this->db->sql_query($sql);

        while ($row = $this->db->sql_fetchrow($result)) {
            $post_sql = 'SELECT post_id, topic_id
                FROM ' . POSTS_TABLE . '
                WHERE poster_id = ' . (int) $row['poster_id'] . '
                AND ABS(post_time - ' . (int) $row['filetime'] . ') < 1800
                ORDER BY ABS(post_time - ' . (int) $row['filetime'] . ') ASC';
            $post_result = $this->db->sql_query_limit($post_sql, 1);
            $post_row = $this->db->sql_fetchrow($post_result);
            $this->db->sql_freeresult($post_result);

            if ($post_row) {
                $update_sql = 'UPDATE ' . ATTACHMENTS_TABLE . '
                    SET post_msg_id = ' . (int) $post_row['post_id'] . ',
                        topic_id = ' . (int) $post_row['topic_id'] . '
                    WHERE attach_id = ' . (int) $row['attach_id'];
                $this->db->sql_query($update_sql);
            }
        }

        $this->db->sql_freeresult($result);
    }
}
