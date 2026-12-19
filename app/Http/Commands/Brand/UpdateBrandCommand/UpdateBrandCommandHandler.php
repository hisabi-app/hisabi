<?php

namespace App\Http\Commands\Brand\UpdateBrandCommand;

use App\Domains\Brand\Services\BrandService;
use Illuminate\Support\Facades\DB;

class UpdateBrandCommandHandler
{
    public function __construct(
        private readonly BrandService $brandService
    ) {}

    public function handle(UpdateBrandCommand $command): UpdateBrandCommandResponse
    {
        return DB::transaction(function () use ($command) {
            $data = $command->data;

            $brand = $this->brandService->update(
                $command->id,
                name: $data['name'] ?? null,
                categoryId: isset($data['category_id']) ? (int) $data['category_id'] : null,
                // Aliases sent empty are cleared; aliases not sent stay
                aliases: array_key_exists('aliases', $data) ? ($data['aliases'] ?? []) : null,
            );
            return new UpdateBrandCommandResponse($brand);
        });
    }
}
