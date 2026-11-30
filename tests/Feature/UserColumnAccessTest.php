<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ColumnProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** لا أحد (غير المدير العام) يغير فرعه أو ملف أعمدته، ولا يمنح المقيّد عرضاً أوسع من عرضه. */
class UserColumnAccessTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    private const MANAGER = ['users.view', 'users.create', 'users.update', 'users.delete', 'branches.delete', 'columnprofiles.update', 'columnprofiles.delete'];

    public function test_own_branch_and_column_profile_cannot_be_changed(): void
    {
        $own = $this->restrictedProfile(['notes']);
        $wider = $this->restrictedProfile(['notes', 'amount']);
        $branch = $this->branch();

        $actors = [
            $this->makeUser(self::MANAGER),
            $this->makeUser(self::MANAGER, ['column_profile_id' => $own->id]),
            $this->makeUser(self::MANAGER, ['branch_id' => $branch->id, 'column_profile_id' => $own->id]),
        ];
        foreach ($actors as $actor) {
            foreach ([['column_profile_id' => $wider->id], ['column_profile_id' => $actor->column_profile_id ? '' : $own->id]] as $change) {
                $this->save($actor, $actor, $change)->assertSessionHasErrors('column_profile_id');
            }
            if (! $actor->branch_id) {
                $this->save($actor, $actor, ['branch_id' => $branch->id])->assertSessionHasErrors('branch_id');
            }
            $fresh = $actor->fresh();
            $this->assertSame([$actor->branch_id, $actor->column_profile_id], [$fresh->branch_id, $fresh->column_profile_id]);

            // بقية بياناته تُحفظ
            $this->save($actor, $actor, [])->assertSessionHasNoErrors()->assertRedirect(route('users.index'));
            $this->assertSame('اسم من النموذج', $actor->fresh()->name);
        }

        $admin = $this->makeSuperAdmin();
        $this->save($admin, $admin, ['column_profile_id' => $own->id])->assertSessionHasNoErrors();
        $this->assertSame($own->id, (int) $admin->fresh()->column_profile_id);
    }

    public function test_the_form_locks_own_branch_and_profile(): void
    {
        $actor = $this->makeUser(self::MANAGER, ['column_profile_id' => $this->restrictedProfile(['notes'])->id]);

        $html = $this->actingAs($actor)->get(route('users.edit', $actor->id))->assertOk()->getContent();

        foreach (['branch_id', 'column_profile_id'] as $field) {
            $this->assertMatchesRegularExpression('/<select name="'.$field.'"[^>]*\sdisabled/', $html);
            $this->assertStringContainsString('<input type="hidden" name="'.$field.'" value="'.$actor->{$field}.'">', $html);
        }
        $other = $this->makeUser([], ['column_profile_id' => $actor->column_profile_id]);
        $html = $this->actingAs($actor)->get(route('users.edit', $other->id))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/<select name="column_profile_id"[^>]*\sdisabled/', $html);
    }

    public function test_restricted_actor_cannot_grant_a_broader_view(): void
    {
        $own = $this->restrictedProfile(['notes', 'phone_number1']);
        $narrower = $this->restrictedProfile(['notes']);
        $wider = $this->restrictedProfile(['notes', 'amount']);
        $open = ColumnProfile::create(['name' => 'مفتوح '.Str::random(8), 'columns' => ['notes'], 'restricted' => false]);
        $actor = $this->makeUser(self::MANAGER, ['column_profile_id' => $own->id]);
        $target = $this->makeUser([], ['column_profile_id' => $own->id]);

        foreach (['', $wider->id, $open->id] as $profileId) {
            $this->save($actor, $target, ['column_profile_id' => $profileId])->assertSessionHasErrors('column_profile_id');
            $this->assertSame($own->id, (int) $target->fresh()->column_profile_id);

            $username = 'new_'.Str::random(10);
            $this->actingAs($actor)->post(route('users.store'), $this->form(['username' => $username, 'password' => 'secret-1', 'confirm_password' => 'secret-1', 'column_profile_id' => $profileId]))
                ->assertSessionHasErrors('column_profile_id');
            $this->assertDatabaseMissing('users', ['username' => $username]);
        }

        $this->save($actor, $target, ['column_profile_id' => $narrower->id])->assertSessionHasNoErrors();
        $this->assertSame($narrower->id, (int) $target->fresh()->column_profile_id);

        // من يرى أكثر منه لا يديره أصلاً (وإلا غيّر كلمة مروره)
        $broad = $this->makeUser();
        $this->save($actor, $broad, ['password' => 'taken-over'])->assertForbidden();
        $this->actingAs($actor)->delete(route('users.destroy', $broad->id))->assertForbidden();
    }

    public function test_unrestricted_manager_still_assigns_any_profile_to_others(): void
    {
        $actor = $this->makeUser(self::MANAGER);
        $target = $this->makeUser();

        $this->save($actor, $target, ['column_profile_id' => $this->restrictedProfile(['amount'])->id])->assertSessionHasNoErrors();
        $this->save($actor, $target->fresh(), ['column_profile_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($target->fresh()->column_profile_id);
    }

    public function test_restricted_actor_cannot_widen_a_profile_or_remove_own_restriction(): void
    {
        $own = $this->restrictedProfile(['notes']);
        $used = $this->restrictedProfile(['notes']);
        $this->makeUser([], ['column_profile_id' => $used->id]);
        $actor = $this->makeUser(self::MANAGER, ['column_profile_id' => $own->id]);
        $payload = fn (ColumnProfile $profile, array $columns, int $restricted) => ['name' => $profile->name, 'columns' => $columns, 'restricted' => $restricted];

        $this->actingAs($actor)->put(route('column-profiles.update', $own->id), $payload($own, ['notes'], 0))->assertForbidden();
        $this->actingAs($actor)->delete(route('column-profiles.destroy', $own->id))->assertForbidden();
        $this->actingAs($actor)->delete(route('column-profiles.destroy', $used->id))->assertForbidden();
        $this->actingAs($actor)->put(route('column-profiles.update', $used->id), $payload($used, ['notes', 'amount'], 1))->assertSessionHasErrors('columns');
        $this->actingAs($actor)->put(route('column-profiles.update', $used->id), $payload($used, ['notes'], 0))->assertSessionHasErrors('columns');
        $this->assertTrue($own->fresh()->restricted);
        $this->assertSame(['notes'], $used->fresh()->columns);
    }

    public function test_own_branch_cannot_be_deleted(): void
    {
        $branch = $this->branch();
        $actor = $this->makeUser(self::MANAGER, ['branch_id' => $branch->id]);

        $this->actingAs($actor)->delete(route('branches.destroy', $branch->id))->assertForbidden();

        $this->assertNotNull(Branch::find($branch->id));
        $this->assertSame($branch->id, (int) $actor->fresh()->branch_id);
    }

    private function save(User $actor, User $target, array $data)
    {
        return $this->actingAs($actor)->put(route('users.update', $target->id), $this->form($data + [
            'username' => $target->username,
            'branch_id' => $target->branch_id,
            'column_profile_id' => $target->column_profile_id,
            'abilities' => $target->roles()->pluck('role_name')->all(),
        ]));
    }

    private function form(array $data): array
    {
        return $data + ['name' => 'اسم من النموذج', 'email' => '', 'branch_id' => '', 'column_profile_id' => ''];
    }
}
