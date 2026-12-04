<?php

namespace digioz\attachsubfolder\migrations;

class move_existing_attachments extends \phpbb\db\migration\migration
{
    public function effectively_installed()
    {
        return isset($this->config['attachsubfolder_migration_complete']);
    }

    static public function depends_on()
    {
        return array('\phpbb\db\migration\data\v31x\v314');
    }

    /**
     * Existing files are no longer moved here: moving them without updating physical_filename broke their
     * downloads, and a large board can't move its files inside the web request that enables the extension.
     * Run "php bin/phpbbcli.php attachsubfolder:move" after enabling instead.
     */
    public function update_data()
    {
        return array(
            array('config.add', array('attachsubfolder_migration_complete', 1)),
        );
    }
}
