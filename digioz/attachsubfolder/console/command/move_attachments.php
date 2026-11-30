<?php
namespace digioz\attachsubfolder\console\command;

use digioz\attachsubfolder\service\path_resolver;
use phpbb\console\command\command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class move_attachments extends command
{
    /** @var \phpbb\db\driver\driver_interface */
    protected $db;

    /** @var path_resolver */
    protected $resolver;

    /** @var string */
    protected $phpbb_root_path;

    public function __construct(\phpbb\user $user, \phpbb\db\driver\driver_interface $db, path_resolver $resolver, $phpbb_root_path)
    {
        $this->db = $db;
        $this->resolver = $resolver;
        $this->phpbb_root_path = $phpbb_root_path;

        parent::__construct($user);
    }

    protected function configure()
    {
        $this
            ->setName('attachsubfolder:move')
            ->setDescription('Move attachments from the upload root into subfolders and record existing subfolder paths in the database')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would change without moving files or updating the database')
            ->addOption('scan', null, InputOption::VALUE_NONE, 'Walk the whole upload directory to find files that are in neither the root nor the expected folder')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Attachment rows per database batch', 1000);
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $io = new SymfonyStyle($input, $output);
        $dry_run = (bool) $input->getOption('dry-run');
        $batch = max(1, (int) $input->getOption('batch'));
        $verbose = $output->isVerbose();

        $io->title('Attachment subfolders (' . $this->resolver->get_mode() . ' mode'
            . ($this->resolver->get_mode() === path_resolver::MODE_DATE ? ', format ' . $this->resolver->get_date_format() : '')
            . ($dry_run ? ', DRY RUN' : '') . ')');

        $stats = ['rows' => 0, 'moved' => 0, 'indexed' => 0, 'errors' => 0];
        $unresolved = [];
        $seen = [];
        $last_id = 0;

        do {
            // Only posted/sent attachments: pending (orphan) uploads must stay in the root for phpBB to adopt them
            $sql = 'SELECT attach_id, physical_filename, filetime
                FROM ' . ATTACHMENTS_TABLE . '
                WHERE attach_id > ' . (int) $last_id . "
                    AND is_orphan = 0
                    AND physical_filename NOT LIKE '%/%'
                ORDER BY attach_id ASC";
            $result = $this->db->sql_query_limit($sql, $batch);
            $rows = $this->db->sql_fetchrowset($result);
            $this->db->sql_freeresult($result);

            foreach ($rows as $row) {
                $last_id = (int) $row['attach_id'];
                $stats['rows']++;
                $name = $row['physical_filename'];

                if (isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;

                $found = $this->resolver->find_existing($name, $row['filetime']);

                if ($found === $name) {
                    // In the upload root: move it into its subfolder
                    if ($dry_run) {
                        $stats['moved']++;
                        continue;
                    }

                    $new_path = $this->resolver->move_from_root($name, $row['filetime']);
                    if ($new_path === null) {
                        $stats['errors']++;
                        $io->writeln("<error>Could not move $name</error>");
                        continue;
                    }

                    $this->resolver->update_physical_filename($name, $new_path);
                    $stats['moved']++;
                    if ($verbose) {
                        $io->writeln("moved   $name -> $new_path");
                    }
                } else if ($found !== null) {
                    // Already in a subfolder (e.g. legacy date folder): record the path
                    if (!$dry_run) {
                        if (!$this->resolver->adopt_thumbnail($found)) {
                            $stats['errors']++;
                            $io->writeln("<error>Could not move thumb_$name next to $found</error>");
                            continue;
                        }
                        $this->resolver->update_physical_filename($name, $found);
                    }
                    $stats['indexed']++;
                    if ($verbose) {
                        $io->writeln("indexed $name -> $found");
                    }
                } else {
                    $unresolved[$name] = true;
                }
            }

            $io->writeln(sprintf('Rows %d: moved %d, indexed %d, not found %d, errors %d',
                $stats['rows'], $stats['moved'], $stats['indexed'], count($unresolved), $stats['errors']));
        } while (count($rows) === $batch);

        if ($unresolved && $input->getOption('scan')) {
            $io->section('Scanning ' . $this->resolver->get_upload_dir() . ' for ' . count($unresolved) . ' unresolved files');
            $stats['scanned'] = $this->scan($unresolved, $stats, $dry_run, $verbose, $io);
        }

        if ($unresolved) {
            $report = $this->phpbb_root_path . 'store/attachsubfolder_unresolved.txt';
            @file_put_contents($report, implode("\n", array_keys($unresolved)) . "\n");
            $io->warning(count($unresolved) . ' attachment files were not found. List: ' . $report
                . ($input->getOption('scan') ? '' : ' (re-run with --scan to search the whole upload directory)'));
        }

        $io->success(sprintf('%sRows %d: moved %d, indexed %d%s, not found %d, errors %d',
            $dry_run ? '[dry run] ' : '', $stats['rows'], $stats['moved'], $stats['indexed'],
            isset($stats['scanned']) ? ', found by scan ' . $stats['scanned'] : '', count($unresolved), $stats['errors']));

        return $stats['errors'] ? 1 : 0;
    }

    /**
     * Walk the upload directory once and record the path of every unresolved file found in a subfolder.
     */
    private function scan(array &$unresolved, array &$stats, $dry_run, $verbose, SymfonyStyle $io)
    {
        $upload_dir = $this->resolver->get_upload_dir();
        $found = 0;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($upload_dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $file) {
            $name = $file->getFilename();
            if (!isset($unresolved[$name])) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($upload_dir)));
            if (strpos($relative, '/') === false) {
                continue;
            }

            unset($unresolved[$name]);

            if (!$dry_run) {
                if (!$this->resolver->adopt_thumbnail($relative)) {
                    $stats['errors']++;
                    $io->writeln("<error>Could not move thumb_$name next to $relative</error>");
                    if (!$unresolved) {
                        break;
                    }
                    continue;
                }
                $this->resolver->update_physical_filename($name, $relative);
            }
            if ($verbose) {
                $io->writeln("found   $name -> $relative");
            }

            $found++;

            if (!$unresolved) {
                break;
            }
        }

        return $found;
    }
}
