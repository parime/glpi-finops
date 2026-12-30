<?php

/**
 * -------------------------------------------------------------------------
 * FinOps plugin for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/glpi-finops
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Finops;

use CronTask;
use DbUtils;
use GLPIKey;
use GlpiPlugin\Finops\Azure\AzureTransport;
use GlpiPlugin\Finops\Azure\GuzzleAzureTransport;
use GlpiPlugin\Finops\Compat\Base\RecordBase;
use GlpiPlugin\Finops\Files\AllowedFolders;
use GlpiPlugin\Finops\Files\AzureContainer;
use GlpiPlugin\Finops\Files\FileLog;
use GlpiPlugin\Finops\Files\FileReader;
use GlpiPlugin\Finops\Files\FileSourceException;
use GlpiPlugin\Finops\Files\FileStore;
use GlpiPlugin\Finops\Files\LocalFolder;
use GlpiPlugin\Finops\Files\S3Bucket;
use GlpiPlugin\Finops\Install\ImportSourceTables;
use GlpiPlugin\Finops\Sangfor\ScpClient;
use Session;

/**
 * Source de fichiers de coûts lus automatiquement (issue #24) : dossier du serveur, stockage S3 ou compatible,
 * conteneur Azure Blob. Régler une source exige le droit de configuration de GLPI et le droit d'import dans
 * l'entité où ses coûts seront créés ; la tester ou la lire, le droit d'import.
 */
class ImportSource extends RecordBase
{
    use ApiAccountInput;
    use EntraPrincipalInput;

    public const RIGHTNAME = Menu::RIGHTNAME;

    public const KIND_FOLDER = 'folder';
    public const KIND_S3 = 's3';
    public const KIND_AZURE = 'azure';

    /** Colonnes chiffrées par GLPIKey, déclarées dans Hooks::SECURED_FIELDS (security:change_key). */
    public const SECURED_FIELDS = [
        ImportSourceTables::SOURCES . '.access_key_id',
        ImportSourceTables::SOURCES . '.secret_access_key',
        ImportSourceTables::SOURCES . '.client_secret',
    ];

    public const STATUS_OK = 'ok';
    public const STATUS_ERROR = 'error';

    public const CRON_NAME = 'costfiles';

    public static function getTypeName($nb = 0)
    {
        return _n('Automatic file source', 'Automatic file sources', $nb, 'finops');
    }

    /**
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-folder-down';
    }

    /**
     * @return array<string, array{label: string, icon: string}>
     */
    public static function kinds(): array
    {
        return [
            self::KIND_FOLDER => ['label' => __('Server folder', 'finops'), 'icon' => 'ti-folder'],
            self::KIND_S3     => ['label' => __('S3 storage', 'finops'), 'icon' => 'ti-bucket'],
            self::KIND_AZURE  => ['label' => __('Azure Blob', 'finops'), 'icon' => 'ti-brand-azure'],
        ];
    }

    /** Droit d'import du plugin dans une entité de la session. */
    public static function canImportInto(int $entity): bool
    {
        return self::canLaunchRead() && Session::haveAccessToEntity($entity);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->validate($input, false);
    }

    public function cleanDBonPurge()
    {
        FileLog::forgetSource((int) $this->getID());
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validate(array $input, bool $creation): array|false
    {
        $clean = $this->validateIdentity($input, $creation, __('Give the source a name.', 'finops'));
        if ($clean === false) {
            return false;
        }
        $saved = (int) ($this->fields['entities_id'] ?? 0);
        $entity = (int) ($clean['entities_id'] ?? $saved);
        if (!self::canImportInto($entity)) {
            return $this->refuse(__(
                'Not saved: you need the right to import costs in this entity, because the source will create '
                . 'costs in it.',
                'finops'
            ));
        }
        if (!$creation && $entity !== $saved && !FileLog::isEmpty((int) $this->getID())) {
            return $this->refuse(__(
                'The entity cannot change once files have been read: add another source instead.',
                'finops'
            ));
        }
        // Le type ne change plus après la création : les réglages et les secrets sont propres à chacun.
        $kind = (string) ($creation ? ($input['kind'] ?? '') : $this->fields['kind']);
        if ($creation) {
            $clean['kind'] = $kind;
        }
        if ($creation || isset($input['is_scheduled'])) {
            $clean['is_scheduled'] = (int) (bool) ($input['is_scheduled'] ?? 0);
        }
        $settings = match ($kind) {
            self::KIND_FOLDER => $this->validateFolder($input, $creation),
            self::KIND_S3     => $this->validateS3($input, $creation),
            self::KIND_AZURE  => $this->validateAzure($input, $creation),
            default           => $this->refuse(__('Choose a type of source.', 'finops')),
        };

        return $settings === false ? false : $clean + $settings;
    }

    /**
     * Dossier permis choisi dans la liste du serveur, et sous-dossier facultatif.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>|false
     */
    private function validateFolder(array $input, bool $creation): array|false
    {
        if (!$creation && !isset($input['root'])) {
            return [];
        }
        $root = (string) ($input['root'] ?? '');
        $sub = trim(str_replace('\\', '/', trim((string) ($input['subfolder'] ?? ''))), '/');
        try {
            if (!in_array($root, AllowedFolders::all(), true)) {
                throw new FileSourceException(FileSourceException::R_FOLDER_DENIED);
            }
            $folder = $root . ($sub === '' ? '' : '/' . $sub);
            AllowedFolders::resolve($folder);
        } catch (FileSourceException $e) {
            return $this->refuse($e->label());
        }

        return ['folder' => $folder];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validateS3(array $input, bool $creation): array|false
    {
        $clean = [];
        if ($creation || isset($input['api_host'])) {
            // Adresse vide : Amazon S3, dans la région choisie.
            $host = trim((string) ($input['api_host'] ?? ''));
            $clean['url'] = $host === ''
                ? ''
                : ScpClient::urlFromParts($host, (string) ($input['api_port'] ?? ''));
            if ($clean['url'] === null) {
                return $this->refuse(__(
                    'The address of the storage is its name or IP address, with an optional port, without path.',
                    'finops'
                ));
            }
        }
        $region = strtolower(trim((string) ($input['region'] ?? '')));
        $texts = [
            'region' => [$region, S3Bucket::REGION_PATTERN, __('Give the region, for example eu-west-3.', 'finops')],
            'bucket' => [
                trim((string) ($input['bucket'] ?? '')),
                S3Bucket::BUCKET_PATTERN,
                __('Give the exact name of the bucket (lowercase letters, digits, dots and hyphens).', 'finops'),
            ],
        ];
        foreach ($texts as $field => [$value, $pattern, $message]) {
            if (!$creation && !isset($input[$field])) {
                continue;
            }
            if (preg_match($pattern, $value) !== 1) {
                return $this->refuse($message);
            }
            $clean[$field] = $value;
        }
        if ($creation || isset($input['allow_self_signed'])) {
            $clean['allow_self_signed'] = (int) (bool) ($input['allow_self_signed'] ?? 0);
        }
        $secrets = [
            'access_key_id'     => S3Bucket::KEY_PATTERN,
            'secret_access_key' => S3Bucket::SECRET_PATTERN,
        ];
        foreach ($secrets as $field => $pattern) {
            $value = trim((string) ($input[$field] ?? ''));
            if ($value === '' && !$creation) {
                continue;
            }
            if (preg_match($pattern, $value) !== 1) {
                return $this->refuse(__(
                    'Give the access key ID and the secret access key as shown by the storage, without spaces.',
                    'finops'
                ));
            }
            $clean[$field] = (new GLPIKey())->encrypt($value);
        }
        if (!$creation && !isset($clean['secret_access_key']) && !$this->sameStorage($clean)) {
            return $this->refuse(__(
                'Not saved: the storage address or the certificate check changed. Enter the secret access key '
                . 'again: a saved key is only used with the storage it was entered for.',
                'finops'
            ));
        }

        return $this->withPrefix($clean, $input, $creation);
    }

    /**
     * La clé enregistrée reste liée à son stockage : même serveur, et certificat toujours vérifié.
     *
     * @param array<string, mixed> $clean
     */
    private function sameStorage(array $clean): bool
    {
        $unchecked = !empty($clean['allow_self_signed']) && empty($this->fields['allow_self_signed']);
        $saved = (string) $this->fields['url'];
        $new = (string) ($clean['url'] ?? $saved);

        return !$unchecked && ($saved === $new || SecretBinding::sameServer($saved, $new));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function validateAzure(array $input, bool $creation): array|false
    {
        $clean = $this->validatePrincipal($input, $creation, [
            'account' => [
                AzureContainer::ACCOUNT_PATTERN,
                __('A storage account name has 3 to 24 lowercase letters and digits.', 'finops'),
            ],
            'bucket'  => [
                AzureContainer::CONTAINER_PATTERN,
                __('A container name has 3 to 63 lowercase letters, digits and hyphens.', 'finops'),
            ],
        ]);

        return $clean === false ? false : $this->withPrefix($clean, $input, $creation);
    }

    /**
     * @param array<string, mixed> $clean
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function withPrefix(array $clean, array $input, bool $creation): array|false
    {
        if (!$creation && !isset($input['prefix'])) {
            return $clean;
        }
        $prefix = ltrim(trim((string) ($input['prefix'] ?? '')), '/');
        if (preg_match('/^[^\x00-\x1F\x7F]{0,1000}$/uD', $prefix) !== 1) {
            return $this->refuse(__('The prefix is too long or contains forbidden characters.', 'finops'));
        }

        return $clean + ['prefix' => $prefix];
    }

    /**
     * Emplacement de la source, prêt à lire.
     *
     * @throws FileSourceException
     */
    private function store(?AzureTransport $transport): FileStore
    {
        $field = fn (string $name): string => (string) ($this->fields[$name] ?? '');
        $secret = static function (string $name) use ($field): string {
            return $field($name) === '' ? '' : (string) (new GLPIKey())->decrypt($field($name));
        };

        return match ($field('kind')) {
            self::KIND_FOLDER => new LocalFolder($field('folder')),
            self::KIND_S3     => new S3Bucket(
                $transport ?? new GuzzleAzureTransport((bool) $this->fields['allow_self_signed'], true),
                $field('url'),
                $field('region'),
                $field('bucket'),
                $field('prefix'),
                $secret('access_key_id'),
                $secret('secret_access_key')
            ),
            self::KIND_AZURE  => new AzureContainer(
                $transport ?? new GuzzleAzureTransport(false, true),
                $field('account'),
                $field('bucket'),
                $field('prefix'),
                $field('tenant_id'),
                $field('client_id'),
                $secret('client_secret')
            ),
            default           => throw new FileSourceException(FileSourceException::R_SETTINGS),
        };
    }

    /**
     * Liste la source et ouvre un fichier, sans rien écrire.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(?AzureTransport $transport = null, ?FileStore $store = null): array
    {
        try {
            $seen = (new FileReader(
                $store ?? $this->store($transport),
                (int) $this->getID(),
                (int) $this->fields['entities_id']
            ))->preview();
        } catch (FileSourceException $e) {
            return ['ok' => false, 'message' => $e->label()];
        }
        $parts = [];
        if ($seen['found'] > 0) {
            $parts[] = sprintf(
                _n(
                    '%1$d cost file found, %2$d to read.',
                    '%1$d cost files found, %2$d to read.',
                    $seen['found'],
                    'finops'
                ),
                $seen['found'],
                $seen['unread']
            );
        } elseif ($seen['waiting'] === 0) {
            $parts[] = __('GLPI can open it, but it has no cost file yet (.csv or .txt, compressed or not).', 'finops');
        }
        if ($seen['example'] !== '') {
            $parts[] = sprintf(__('First one: %s.', 'finops'), $seen['example']);
        }
        $parts[] = self::waitingLabel($seen['waiting']);
        if ($seen['ignored'] > 0) {
            $parts[] = sprintf(
                _n('%d other file ignored.', '%d other files ignored.', $seen['ignored'], 'finops'),
                $seen['ignored']
            );
        }

        return ['ok' => true, 'message' => implode(' ', array_filter($parts))];
    }

    /**
     * Lit les nouveaux fichiers. Une source n'est lue qu'une fois à la fois, à la main ou par la tâche.
     *
     * @return array{ok: bool, message: string, files: int, created: int, refused: int, waiting: int,
     *     remaining: int, messages: list<string>}
     */
    public function readFiles(?AzureTransport $transport = null, ?FileStore $store = null): array
    {
        global $DB;

        $id = (int) $this->getID();
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        $empty = ['files' => 0, 'created' => 0, 'refused' => 0, 'waiting' => 0, 'remaining' => 0, 'messages' => []];
        $lock = 'finops_importsource_' . $id;
        if (!$DB->getLock($lock)) {
            $busy = new FileSourceException(FileSourceException::R_BUSY);
            return ['ok' => false, 'message' => $busy->label()] + $empty;
        }
        $reader = null;
        $failure = null;
        try {
            $reader = new FileReader($store ?? $this->store($transport), $id, (int) $this->fields['entities_id']);
            $reader->run();
        } catch (FileSourceException $e) {
            $failure = $e;
        } finally {
            $DB->releaseLock($lock);
        }
        // Lecture arrêtée en route : les fichiers déjà importés restent, et sont comptés.
        $result = $reader?->result() ?? $empty;
        $values = [
            'last_read'      => $now,
            'last_status'    => $failure === null ? self::STATUS_OK : self::STATUS_ERROR,
            'last_message'   => $failure === null ? '' : $failure->reason,
            'last_files'     => $result['files'],
            'last_lines'     => $result['created'],
            'last_waiting'   => $result['waiting'],
            'last_remaining' => $result['remaining'],
        ] + ($failure === null ? ['last_success' => $now] : []);
        $DB->update(ImportSourceTables::SOURCES, $values, ['id' => $id]);
        $this->fields = $values + $this->fields;

        return ['ok' => $failure === null, 'message' => $failure?->label() ?? ''] + $result;
    }

    /**
     * Bilan d'une lecture, en clair.
     *
     * @param array{files: int, created: int, waiting: int, remaining: int, ...} $result
     */
    public static function summary(array $result, int $toCheck): string
    {
        $parts = [$result['files'] === 0
            ? __('No new file imported.', 'finops')
            : sprintf(
                _n(
                    '%1$d file imported, new cost lines: %2$d.',
                    '%1$d files imported, new cost lines: %2$d.',
                    $result['files'],
                    'finops'
                ),
                $result['files'],
                $result['created']
            )];
        if ($toCheck > 0) {
            $parts[] = sprintf(
                _n('%d file not imported, to check.', '%d files not imported, to check.', $toCheck, 'finops'),
                $toCheck
            );
        }
        $parts[] = self::waitingLabel($result['waiting']);
        if ($result['remaining'] > 0) {
            $parts[] = sprintf(
                _n(
                    '%d more file will be read next time.',
                    '%d more files will be read next time.',
                    $result['remaining'],
                    'finops'
                ),
                $result['remaining']
            );
        }

        return implode(' ', array_filter($parts));
    }

    private static function waitingLabel(int $waiting): string
    {
        return $waiting === 0 ? '' : sprintf(
            _n(
                '%d file still being written: it will be read next time.',
                '%d files still being written: they will be read next time.',
                $waiting,
                'finops'
            ),
            $waiting
        );
    }

    /** Tâche planifiée activée dans Configuration > Actions automatiques. */
    public static function taskIsOn(): bool
    {
        $task = new CronTask();

        return $task->getFromDBbyName(self::class, self::CRON_NAME)
            && (int) $task->fields['state'] !== CronTask::STATE_DISABLE;
    }

    /**
     * @return array<string, string>
     */
    public static function cronInfo(string $name): array
    {
        return $name === self::CRON_NAME
            ? ['description' => __('Reads the new cost files of the folders and storages set for it', 'finops')]
            : [];
    }

    /**
     * Tâche planifiée, désactivée à l'installation : lit les sources cochées « lecture planifiée ».
     */
    public static function cronCostfiles(CronTask $task): int
    {
        global $DB;

        $done = 0;
        $remaining = 0;
        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => ImportSourceTables::SOURCES,
            'WHERE'  => ['is_scheduled' => 1],
            'ORDER'  => 'id',
        ]);
        foreach ($iterator as $row) {
            $source = new self();
            if (!$source->getFromDB((int) $row['id'])) {
                continue;
            }
            $result = $source->readFiles();
            $done += $result['files'] + $result['refused'];
            // Une source en échec est relue au prochain passage normal, pas aussitôt.
            $remaining += $result['ok'] ? $result['remaining'] : 0;
            $name = (string) $source->fields['name'];
            $task->log($name . ': ' . ($result['ok']
                ? self::summary($result, $result['refused'])
                : $result['message']));
            // Un fichier refusé n'est signalé qu'à la lecture qui le découvre.
            foreach ($result['messages'] as $message) {
                $task->log($name . ': ' . $message);
            }
            $task->addVolume($result['created']);
        }

        // Valeur négative : traitement partiel, les fichiers qui restent sont lus au prochain passage.
        return $remaining > 0 ? -1 : ($done > 0 ? 1 : 0);
    }

    /**
     * Sources des entités de la session, sans aucun secret.
     *
     * @return list<array<string, mixed>>
     */
    public static function listing(bool $withFiles = false): array
    {
        global $DB;

        $kinds = self::kinds();
        $rows = [];
        $iterator = $DB->request([
            'FROM'  => ImportSourceTables::SOURCES,
            'WHERE' => (new DbUtils())->getEntitiesRestrictCriteria(ImportSourceTables::SOURCES, '', '', false),
            'ORDER' => 'name',
        ]);
        foreach ($iterator as $row) {
            $id = (int) $row['id'];
            $error = (string) $row['last_status'] === self::STATUS_ERROR;
            $toCheck = FileLog::toCheck($id);
            $rows[] = [
                'id'                => $id,
                'name'              => (string) $row['name'],
                'kind'              => (string) $row['kind'],
                'kind_label'        => $kinds[$row['kind']]['label'] ?? (string) $row['kind'],
                'icon'              => $kinds[$row['kind']]['icon'] ?? 'ti-file',
                'entities_id'       => (int) $row['entities_id'],
                'entity'            => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'location'          => self::place($row),
                'folder'            => (string) $row['folder'],
                'region'            => (string) $row['region'],
                'account'           => (string) $row['account'],
                'bucket'            => (string) $row['bucket'],
                'prefix'            => (string) $row['prefix'],
                'tenant_id'         => (string) $row['tenant_id'],
                'client_id'         => (string) $row['client_id'],
                'allow_self_signed' => (bool) $row['allow_self_signed'],
                'is_scheduled'      => (bool) $row['is_scheduled'],
                'last_read'         => (string) $row['last_read'],
                'last_success'      => (string) $row['last_success'],
                'status'            => (string) $row['last_status'],
                'failure'           => $error
                    ? (new FileSourceException((string) $row['last_message']))->label()
                    : '',
                'summary'           => (string) $row['last_read'] === '' ? '' : self::summary([
                    'files'     => (int) $row['last_files'],
                    'created'   => (int) $row['last_lines'],
                    'waiting'   => (int) $row['last_waiting'],
                    'remaining' => (int) $row['last_remaining'],
                ], $toCheck),
                'to_check'          => $toCheck,
                'files'             => $withFiles ? FileLog::recent($id) : [],
            ] + self::formAddress((string) $row['url']) + self::formFolder((string) $row['folder']);
        }

        return $rows;
    }

    /**
     * Emplacement en clair, pour l'administrateur.
     *
     * @param array<string, mixed> $row
     */
    private static function place(array $row): string
    {
        return match ($row['kind']) {
            self::KIND_FOLDER => (string) $row['folder'],
            self::KIND_AZURE  => $row['account'] . ' / ' . $row['bucket'] . ' / ' . $row['prefix'],
            default           => ($row['url'] === '' ? 'Amazon S3, ' . $row['region'] : substr((string) $row['url'], 8))
                . ' / ' . $row['bucket'] . ' / ' . $row['prefix'],
        };
    }

    /**
     * @return array{api_host: string, api_port: string}
     */
    private static function formAddress(string $url): array
    {
        $parts = ScpClient::urlParts($url);

        return ['api_host' => $parts['host'], 'api_port' => $parts['port']];
    }

    /**
     * @return array{root: string, subfolder: string}
     */
    private static function formFolder(string $folder): array
    {
        $root = AllowedFolders::rootOf($folder, AllowedFolders::all()) ?? '';

        return ['root' => $root, 'subfolder' => $root === '' ? '' : ltrim(substr($folder, strlen($root)), '/')];
    }
}
