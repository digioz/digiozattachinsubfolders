<?php

namespace digioz\attachsubfolder\migrations;

class v110_storage_mode extends \phpbb\db\migration\migration
{
    public function effectively_installed()
    {
        return isset($this->config['attachsubfolder_mode']);
    }

    static public function depends_on()
    {
        return array('\digioz\attachsubfolder\migrations\move_existing_attachments');
    }

    public function update_data()
    {
        return array(
            // hash: <md5[0..1]>/<md5[2..3]>/   date: folders from the attachment's filetime using attachsubfolder_date_format
            array('config.add', array('attachsubfolder_mode', 'hash')),
            // PHP date() format; 'Y/F/j' = 2015/January/5, as written by the phpBB 3.0 "Attachment storage MOD"
            array('config.add', array('attachsubfolder_date_format', 'Y/F/j')),
        );
    }
}
