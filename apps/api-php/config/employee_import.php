<?php

return [
    // Optional JSON status file {ok, finishedAt} written by the backup job; when set, a commit needs a backup < 24h old.
    'backup_status_file' => env('BACKUP_STATUS_FILE'),
];
