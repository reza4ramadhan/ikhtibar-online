<?php

namespace App\Filament\Resources\Cohorts\Pages;

use App\Filament\Resources\Cohorts\CohortResource;
use App\Models\Cohort;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCohort extends CreateRecord
{
    protected static string $resource = CohortResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $cohort = new Cohort($data);
        $cohort->created_by = auth()->id();
        $cohort->save();

        return $cohort;
    }
}
