<?php

use App\Domain\Import\Plans\PlanImporters;
use App\Domain\Import\Training\TrainingImporters;

/*
| The file importers (App\Domain\Import\ImportRunner) and the stores they write to. mp:demo-seed
| writes its synthetic season as a snapshot folder and runs the `training` and `plans` groups on
| it; the Strava inbox runs the activity and stream importers over its staging folder.
|
| `importers` is the run order, by group. A group is either the class name of an
| App\Domain\Import\ImporterGroup (so a module lists its own importers in its own namespace and
| never edits this file), or a list of App\Domain\Import\Importer class names. Later groups may
| rely on earlier ones: plans point at activities and races.
*/

return [

    // The raw store: every Strava response as received, per user
    // ({raw_root}/{user}/activities/{id}.json, {raw_root}/{user}/streams/{id}.json.gz).
    // activities.raw_path ("activities/{id}.json") and activity_streams.path are relative to the
    // owner's folder, {raw_root}/{user_id}/ (App\Domain\Import\Training\RawStore reads them).
    'raw_root' => env('MP_RAW_ROOT', storage_path('app/raw')),

    // The photo store: {uploads_root}/{user}/food/<name>, .../strength/<name>; photos.path is
    // relative to the owner's folder (App\Domain\Photos\PhotoStore).
    'uploads_root' => env('MP_UPLOADS_ROOT', storage_path('app/uploads')),

    'importers' => [
        'training' => TrainingImporters::class,
        'plans' => PlanImporters::class,
    ],

];
