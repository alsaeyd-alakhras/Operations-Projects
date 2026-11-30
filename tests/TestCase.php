<?php

namespace Tests;

use App\Models\Record;
use App\Models\RoleUser;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * يعمل قبل أي trait يلمس القاعدة (مثل DatabaseTransactions).
     */
    protected function setUpTraits()
    {
        $this->guardTestDatabase();

        return parent::setUpTraits();
    }

    /**
     * رفض التشغيل على أي قاعدة لا ينتهي اسمها بـ"-test" حتى لا تُلمس البيانات الحقيقية.
     * يُفحص اسم القاعدة في الإعدادات والقاعدة المتصل بها فعلياً.
     */
    private function guardTestDatabase(): void
    {
        $configured = (string) DB::connection()->getDatabaseName();
        $this->assertTestDatabaseName($configured);
        $this->assertTestDatabaseName((string) DB::selectOne('select database() as name')->name);
    }

    private function assertTestDatabaseName(string $name): void
    {
        if (! str_ends_with($name, '-test')) {
            throw new RuntimeException("الاختبارات مرفوضة على القاعدة \"{$name}\": يجب أن ينتهي اسمها بـ -test (انظر phpunit.xml، واحذف أي config cache).");
        }
    }

    /** مستخدم عادي بالصلاحيات المعطاة (صيغة records.view). */
    protected function makeUser(array $abilities = [], array $attributes = []): User
    {
        $user = User::factory()->create($attributes + ['username' => 'u_'.Str::random(16)]);
        foreach ($abilities as $ability) {
            RoleUser::create(['role_name' => $ability, 'user_id' => $user->id, 'ability' => 'allow']);
        }

        return $user->fresh();
    }

    protected function makeSuperAdmin(array $attributes = []): User
    {
        return $this->makeUser([], $attributes + ['super_admin' => 1]);
    }

    /** سجل بدون أحداث المراقب (المراقب يحتاج مستخدماً مسجلاً للدخول). */
    protected function makeRecord(array $attributes = []): Record
    {
        $record = Record::withoutEvents(fn () => Record::factory()->create($attributes + ['user_id' => null, 'user_name' => 'منشئ السجل']));

        return $this->freshRecord($record);
    }

    /** السجل كما هو في القاعدة، بدون قيد الفرع. */
    protected function freshRecord(Record $record): Record
    {
        return Record::withoutGlobalScopes()->findOrFail($record->id);
    }
}
