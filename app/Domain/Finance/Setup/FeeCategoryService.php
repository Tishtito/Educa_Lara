<?php

declare(strict_types=1);

namespace App\Domain\Finance\Setup;

use App\Domain\Finance\Enums\FeeKind;
use App\Domain\Finance\Exceptions\FinanceRuleViolation;
use App\Domain\Finance\Models\FeeAward;
use App\Domain\Finance\Models\FeeCategory;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\FeeRefund;
use App\Domain\Finance\Models\FeeStructureItem;
use Illuminate\Support\Facades\DB;

/** The school's own fee types. None exist until the school adds them or asks for the suggestions. */
class FeeCategoryService
{
    /** Suggestions only: ordinary rows once added, free to rename or delete. */
    private const STARTER = [
        ['Tuition fees', 'Teaching and learning for the term.', FeeKind::Income],
        ['Boarding fees', 'Accommodation and care for boarders.', FeeKind::Income],
        ['Caution money', 'Held against damage or loss and refunded when the pupil leaves.', FeeKind::RefundableDeposit],
        ['Transport fees', 'The school bus or van.', FeeKind::Income],
        ['Uniform fees', 'School uniform and games kit.', FeeKind::Income],
        ['Activity fees', 'Clubs, sports and co-curricular activities.', FeeKind::Income],
        ['Registration fees', 'Charged once when a pupil joins.', FeeKind::Income],
        ['Development fees', 'Buildings and school improvement.', FeeKind::Income],
        ['Educational tours', 'Trips and excursions.', FeeKind::Income],
        ['Examination fees', 'Setting, printing and marking of exams.', FeeKind::Income],
        ['Meals fees', 'Lunch and snacks.', FeeKind::Income],
        ['Other approved charges', 'Any other charge the school has approved.', FeeKind::Income],
    ];

    /** @param  array<string, mixed>  $data */
    public function create(int $schoolId, array $data): FeeCategory
    {
        return FeeCategory::query()->create($data + [
            'school_id' => $schoolId,
            'sort_order' => $this->nextOrder(),
            'is_active' => true,
        ]);
    }

    /** @param  array<string, mixed>  $data */
    public function update(FeeCategory $category, array $data): FeeCategory
    {
        return DB::transaction(function () use ($category, $data): FeeCategory {
            // Locked so an invoice cannot bill this type between the check and the change.
            $category = FeeCategory::query()->lockForUpdate()->findOrFail($category->id);

            if (isset($data['kind']) && FeeKind::from($data['kind']) !== $category->kind && $this->billed($category)) {
                throw new FinanceRuleViolation("{$category->name} has been billed, so it cannot change between income and refundable deposit. Create a new fee type instead.");
            }

            $category->fill($data)->save();

            return $category;
        });
    }

    public function delete(FeeCategory $category): void
    {
        DB::transaction(function () use ($category): void {
            $category = FeeCategory::query()->lockForUpdate()->findOrFail($category->id);

            if ($this->inUse($category)) {
                throw new FinanceRuleViolation("{$category->name} is in use. Deactivate it instead.");
            }

            $category->delete();
        });
    }

    /** @return int how many were added */
    public function addStarter(int $schoolId): int
    {
        $order = $this->nextOrder();
        $added = 0;

        foreach (self::STARTER as [$name, $description, $kind]) {
            // firstOrCreate also survives two people pressing the button together.
            $category = FeeCategory::query()->firstOrCreate(
                ['school_id' => $schoolId, 'name' => $name],
                ['description' => $description, 'kind' => $kind, 'sort_order' => $order],
            );

            if ($category->wasRecentlyCreated) {
                $added++;
                $order++;
            }
        }

        return $added;
    }

    public function inUse(FeeCategory $category): bool
    {
        return $this->billed($category)
            || FeeStructureItem::query()->where('fee_category_id', $category->id)->exists()
            || FeeRefund::query()->where('fee_category_id', $category->id)->exists()
            || FeeAward::query()->whereHas('categories', fn ($q) => $q->whereKey($category->id))->exists();
    }

    private function billed(FeeCategory $category): bool
    {
        return FeeDocumentLine::query()->where('fee_category_id', $category->id)->exists();
    }

    private function nextOrder(): int
    {
        return (int) FeeCategory::query()->max('sort_order') + 1;
    }
}
