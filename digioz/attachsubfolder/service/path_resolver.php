<?php
namespace digioz\attachsubfolder\service;

/**
 * Works out where an attachment lives (or should live) below the upload directory.
 *
 * physical_filename in the attachments table holds the path relative to the upload directory,
 * e.g. "ab/cd/2_0123..." (hash mode) or "2015/January/5/2_0123..." (date mode). Thumbnails sit
 * next to the file as "thumb_<basename>".
 */
class path_resolver
{
    const MODE_HASH = 'hash';
    const MODE_DATE = 'date';

    /** Matches the legacy "Attachment storage MOD": getdate() year / full month name / day without leading zero */
    const DEFAULT_DATE_FORMAT = 'Y/F/j';

    /** @var \phpbb\config\config */
    protected $config;

    /** @var \phpbb\db\driver\driver_interface */
    protected $db;

    /** @var string */
    protected $phpbb_root_path;

    public function __construct(\phpbb\config\config $config, \phpbb\db\driver\driver_interface $db, $phpbb_root_path)
    {
        $this->config = $config;
        $this->db = $db;
        $this->phpbb_root_path = $phpbb_root_path;
    }

    /**
     * Absolute upload directory with trailing slash.
     */
    public function get_upload_dir()
    {
        return rtrim($this->phpbb_root_path, '/\\') . '/' . trim($this->config['upload_path'], '/\\') . '/';
    }

    public function get_mode()
    {
        return (isset($this->config['attachsubfolder_mode']) && $this->config['attachsubfolder_mode'] === self::MODE_DATE)
            ? self::MODE_DATE
            : self::MODE_HASH;
    }

    public function get_date_format()
    {
        return !empty($this->config['attachsubfolder_date_format'])
            ? $this->config['attachsubfolder_date_format']
            : self::DEFAULT_DATE_FORMAT;
    }

    /**
     * Subfolder (with trailing slash) a file should be stored in for the configured mode.
     */
    public function get_target_subfolder($basename, $filetime)
    {
        if ($this->get_mode() === self::MODE_DATE)
        {
            $filetime = (int) $filetime;
            return $this->date_subfolder($filetime > 0 ? $filetime : time());
        }

        return $this->hash_subfolder($basename);
    }

    /**
     * Locate an existing file for a bare physical filename without moving anything.
     *
     * Checks the upload root, then the date folder for filetime and ±1 day (the legacy MOD derived the
     * folder from filetime in the server's timezone, so midnight/timezone edges land on an adjacent day),
     * then the hash folder.
     *
     * @return string|null Path relative to the upload directory, or null if not found
     */
    public function find_existing($basename, $filetime)
    {
        $upload_dir = $this->get_upload_dir();

        if (is_file($upload_dir . $basename))
        {
            return $basename;
        }

        $candidates = array();
        $filetime = (int) $filetime;
        if ($filetime > 0)
        {
            foreach (array(0, -86400, 86400) as $offset)
            {
                $candidates[] = $this->date_subfolder($filetime + $offset);
            }
        }
        $candidates[] = $this->hash_subfolder($basename);

        foreach (array_unique($candidates) as $subfolder)
        {
            if (is_file($upload_dir . $subfolder . $basename))
            {
                return $subfolder . $basename;
            }
        }

        return null;
    }

    /**
     * Move a file (and its thumbnail) from the upload root into its target subfolder.
     *
     * @return string|null New relative path, or null if the file is not in the root or could not be moved
     */
    public function move_from_root($basename, $filetime)
    {
        $upload_dir = $this->get_upload_dir();
        $source = $upload_dir . $basename;

        if (strpos($basename, '/') !== false || !is_file($source))
        {
            return null;
        }

        $subfolder = $this->get_target_subfolder($basename, $filetime);
        $target_dir = $upload_dir . $subfolder;

        if (!is_dir($target_dir) && !@mkdir($target_dir, 0755, true) && !is_dir($target_dir))
        {
            return null;
        }

        $target = $target_dir . $basename;
        $thumb_source = $upload_dir . 'thumb_' . $basename;
        $thumb_target = $target_dir . 'thumb_' . $basename;
        $has_thumb = is_file($thumb_source);

        // Resolve conflicts before touching anything: a differing file already at the destination is left alone
        $main_exists = file_exists($target);
        if ($main_exists && !$this->files_identical($source, $target))
        {
            return null;
        }

        $thumb_exists = $has_thumb && file_exists($thumb_target);
        if ($thumb_exists && !$this->files_identical($thumb_source, $thumb_target))
        {
            return null;
        }

        if (!$main_exists && !@rename($source, $target))
        {
            return null;
        }

        if ($has_thumb && !$thumb_exists && !@rename($thumb_source, $thumb_target))
        {
            // Keep file and thumbnail together: undo the main move so the row keeps pointing at the root
            if (!$main_exists)
            {
                @rename($target, $source);
            }
            return null;
        }

        // Same content already in place (e.g. re-copied into the root by a later sync): drop the root duplicates
        if ($main_exists)
        {
            @unlink($source);
        }
        if ($thumb_exists)
        {
            @unlink($thumb_source);
        }

        return $subfolder . $basename;
    }

    /**
     * Move a thumbnail left in the upload root next to its file at $path (a subfolder path). Call before
     * recording $path in the database so thumbnail requests keep resolving.
     *
     * @return bool True if no root thumbnail is left behind, false on a differing duplicate or failed move
     */
    public function adopt_thumbnail($path)
    {
        $upload_dir = $this->get_upload_dir();
        $basename = basename($path);
        $root_thumb = $upload_dir . 'thumb_' . $basename;

        if (strpos($path, '/') === false || !is_file($root_thumb))
        {
            return true;
        }

        $target = $upload_dir . dirname($path) . '/thumb_' . $basename;
        if (file_exists($target))
        {
            if (!$this->files_identical($root_thumb, $target))
            {
                return false;
            }
            @unlink($root_thumb);
            return true;
        }

        return @rename($root_thumb, $target);
    }

    /**
     * Byte-for-byte content comparison (size first, then SHA-256).
     */
    protected function files_identical($a, $b)
    {
        if (!is_file($a) || !is_file($b) || filesize($a) !== filesize($b))
        {
            return false;
        }

        $hash_a = @hash_file('sha256', $a);
        $hash_b = @hash_file('sha256', $b);

        return $hash_a !== false && $hash_b !== false && hash_equals($hash_a, $hash_b);
    }

    /**
     * Point every attachment row using $old_name at $new_path (copied topics can share one physical file).
     */
    public function update_physical_filename($old_name, $new_path)
    {
        $sql = 'UPDATE ' . ATTACHMENTS_TABLE . "
            SET physical_filename = '" . $this->db->sql_escape($new_path) . "'
            WHERE physical_filename = '" . $this->db->sql_escape($old_name) . "'";
        $this->db->sql_query($sql);

        return (int) $this->db->sql_affectedrows();
    }

    /**
     * Find the stored path of another row that references the same file (e.g. rows created by
     * "copy topic", which stores only the basename).
     *
     * @return string|null
     */
    public function find_path_by_basename($basename)
    {
        $sql = 'SELECT physical_filename
            FROM ' . ATTACHMENTS_TABLE . '
            WHERE physical_filename ' . $this->db->sql_like_expression($this->db->get_any_char() . '/' . $basename);
        $result = $this->db->sql_query_limit($sql, 1);
        $path = $this->db->sql_fetchfield('physical_filename');
        $this->db->sql_freeresult($result);

        return ($path !== false && is_file($this->get_upload_dir() . $path)) ? $path : null;
    }

    protected function date_subfolder($timestamp)
    {
        $subfolder = $this->safe_date_path(date($this->get_date_format(), $timestamp));
        if ($subfolder === null)
        {
            $subfolder = $this->safe_date_path(date(self::DEFAULT_DATE_FORMAT, $timestamp));
        }

        return $subfolder . '/';
    }

    /**
     * Normalise a formatted date into a relative path, or null if the format produced something unsafe
     * (absolute path, drive/stream prefix, null byte, empty or "."/".." segments).
     */
    protected function safe_date_path($formatted)
    {
        $formatted = trim(str_replace('\\', '/', (string) $formatted), '/');

        if ($formatted === '' || strpos($formatted, ':') !== false || strpos($formatted, "\0") !== false)
        {
            return null;
        }

        foreach (explode('/', $formatted) as $part)
        {
            if ($part === '' || $part === '.' || $part === '..')
            {
                return null;
            }
        }

        return $formatted;
    }

    protected function hash_subfolder($basename)
    {
        $md5 = md5($basename);
        return substr($md5, 0, 2) . '/' . substr($md5, 2, 2) . '/';
    }
}
