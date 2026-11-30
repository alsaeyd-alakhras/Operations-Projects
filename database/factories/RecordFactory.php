<?php

namespace Database\Factories;

use App\Models\Record;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * الحالة الافتراضية: سجل جديد مكتمل في صفحة «جديد» بلا فرع.
 *
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Record>
 */
class RecordFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'date' => $this->faker->date(),
            'name' => $this->faker->name(),
            'financier_number' => (string) $this->faker->numberBetween(1, 100),
            'age' => $this->faker->numberBetween(1, 80),
            'patient_ID' => (string) $this->faker->numberBetween(100000000, 999999999),
            'phone_number1' => '059'.$this->faker->numerify('#######'),
            'phone_number2' => '056'.$this->faker->numerify('#######'),
            'operation' => $this->faker->word(),
            'doctor' => $this->faker->word(),
            'amount' => $this->faker->numberBetween(1, 1000),
            'doctor_share' => $this->faker->numberBetween(1, 100),
            'anesthesiologists_share' => $this->faker->numberBetween(1, 100),
            'anesthesia' => $this->faker->word(),
            'bed' => $this->faker->numberBetween(1, 100),
            'private' => $this->faker->numberBetween(1, 100),
            'done' => false,
            'notes' => $this->faker->sentence(),
            'address' => $this->faker->word(),
            'displacement_address' => $this->faker->word(),
            'displacement_status' => $this->faker->randomElement(array_keys(Record::DISPLACEMENT_STATUSES)),
            'income_status' => $this->faker->randomElement(array_keys(Record::INCOME_STATUSES)),
            'family_burden' => $this->faker->randomElement(array_keys(Record::FAMILY_BURDENS)),
            'distributed' => $this->faker->boolean(),
            'nomination_source' => Record::SOURCE_SECRETARIAT,
            'branch_id' => null,
            'eligible' => null,
            'branch_notes' => null,
            'management_status' => null,
            'management_notes' => null,
            'user_id' => null,
            'user_name' => $this->faker->userName(),
        ];
    }

    /** سجل قديم (جهة الترشيح فارغة). يبقى كذلك فقط عند الإنشاء بدون أحداث الموديل. */
    public function legacy(): static
    {
        return $this->state(['nomination_source' => null]);
    }

    public function forBranch(int $branchId): static
    {
        return $this->state(['branch_id' => $branchId]);
    }

    public function eligible(bool $eligible = true): static
    {
        return $this->state(['eligible' => $eligible, 'branch_notes' => $eligible ? null : 'سبب المكتب']);
    }

    public function approved(): static
    {
        return $this->state(['management_status' => 'approved']);
    }

    public function rejected(): static
    {
        return $this->state(['management_status' => 'rejected', 'management_notes' => 'سبب الإدارة']);
    }

    public function done(): static
    {
        return $this->state(['done' => true]);
    }

    public function archived(): static
    {
        return $this->state(['archived' => 1]);
    }
}
