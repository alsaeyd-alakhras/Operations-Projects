<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** 0-أ.5: إدارة المستخدمين. */
class UserPermissionsTest extends TestCase
{
    use DatabaseTransactions;

    private const MANAGER = ['users.view', 'users.create', 'users.update', 'users.delete', 'records.view'];

    public function test_super_admin_flag_is_never_taken_from_the_form(): void
    {
        foreach ([$this->makeUser(self::MANAGER), $this->makeSuperAdmin()] as $actor) {
            $username = 'new_'.Str::random(10);
            $this->actingAs($actor)->post(route('users.store'), $this->form(['username' => $username, 'super_admin' => 1, 'password' => 'secret-1', 'confirm_password' => 'secret-1']))
                ->assertRedirect(route('users.index'));
            $this->assertDatabaseHas('users', ['username' => $username, 'super_admin' => 0]);

            $target = $this->makeUser();
            foreach (['', 'secret-2'] as $password) {
                $this->actingAs($actor)->put(route('users.update', $target->id), $this->form(['username' => $target->username, 'super_admin' => 1, 'password' => $password, 'id' => 999999, 'last_activity' => '2001-01-01 00:00:00']))
                    ->assertRedirect(route('users.index'));
                $this->assertDatabaseHas('users', ['id' => $target->id, 'super_admin' => 0, 'name' => 'اسم من النموذج']);
                $this->assertNotSame('2001-01-01 00:00:00', (string) $target->fresh()->last_activity);
            }
        }
    }

    public function test_update_ability_allows_editing(): void
    {
        $actor = $this->makeUser(['users.update']);
        $target = $this->makeUser();

        $this->actingAs($actor)->get(route('users.edit', $target->id))->assertOk();
        $this->actingAs($actor)->put(route('users.update', $target->id), $this->form(['username' => $target->username]))->assertRedirect(route('users.index'));
        $this->assertSame('اسم من النموذج', $target->fresh()->name);
    }

    public function test_editing_and_deleting_need_their_abilities(): void
    {
        $actor = $this->makeUser(['users.view', 'users.create']);
        $target = $this->makeUser();

        $this->actingAs($actor)->get(route('users.edit', $target->id))->assertForbidden();
        $this->actingAs($actor)->put(route('users.update', $target->id), $this->form(['username' => $target->username]))->assertForbidden();
        $this->actingAs($actor)->delete(route('users.destroy', $target->id))->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $target->id, 'name' => $target->name]);
    }

    public function test_empty_password_keeps_the_old_one(): void
    {
        $actor = $this->makeSuperAdmin();
        $target = $this->makeUser([], ['password' => Hash::make('old-secret')]);

        $this->actingAs($actor)->put(route('users.update', $target->id), $this->form(['username' => $target->username, 'password' => '']))->assertRedirect(route('users.index'));
        $this->assertTrue(Hash::check('old-secret', $target->fresh()->password));

        $this->actingAs($actor)->put(route('users.update', $target->id), $this->form(['username' => $target->username, 'password' => 'new-secret']))->assertRedirect(route('users.index'));
        $this->assertTrue(Hash::check('new-secret', $target->fresh()->password));
    }

    public function test_only_a_super_admin_manages_a_super_admin(): void
    {
        $actor = $this->makeUser(self::MANAGER);
        $admin = $this->makeSuperAdmin();

        $this->assertCannotManage($actor, $admin);

        $this->actingAs($this->makeSuperAdmin())->put(route('users.update', $admin->id), $this->form(['username' => $admin->username]))->assertRedirect(route('users.index'));
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'name' => 'اسم من النموذج', 'super_admin' => 1]);
        $this->actingAs($this->makeSuperAdmin())->delete(route('users.destroy', $admin->id))->assertRedirect(route('users.index'));
        $this->assertDatabaseMissing('users', ['id' => $admin->id]);
    }

    public function test_cannot_manage_a_user_with_abilities_the_actor_lacks(): void
    {
        $actor = $this->makeUser(self::MANAGER);

        $this->assertCannotManage($actor, $this->makeUser(['records.view', 'records.financial']));
    }

    public function test_can_manage_a_user_whose_abilities_are_within_own(): void
    {
        $actor = $this->makeUser(self::MANAGER);
        // صلاحية قديمة غير موجودة في abilities.php لا تمنح شيئاً فلا تمنع الإدارة
        $target = $this->makeUser(['records.view', 'users.edit']);

        $this->actingAs($actor)->put(route('users.update', $target->id), $this->form(['username' => $target->username, 'abilities' => ['records.view', 'users.view']]))
            ->assertRedirect(route('users.index'))->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['records.view', 'users.view'], $this->abilitiesOf($target));

        $this->actingAs($actor)->delete(route('users.destroy', $target->id))->assertRedirect(route('users.index'));
        $this->assertDatabaseMissing('users', ['id' => $target->id]);
    }

    public function test_nobody_deletes_their_own_account(): void
    {
        foreach ([$this->makeUser(self::MANAGER), $this->makeSuperAdmin()] as $actor) {
            $this->actingAs($actor)->delete(route('users.destroy', $actor->id))->assertForbidden();
            $this->assertDatabaseHas('users', ['id' => $actor->id]);
        }
    }

    public function test_abilities_must_exist_and_be_owned_by_the_actor(): void
    {
        $actor = $this->makeUser(self::MANAGER);
        $target = $this->makeUser(['records.view']);

        foreach (['records.financial', 'made.up'] as $forbidden) {
            $username = 'new_'.Str::random(10);
            $this->actingAs($actor)->post(route('users.store'), $this->form(['username' => $username, 'password' => 'secret-1', 'confirm_password' => 'secret-1', 'abilities' => ['records.view', $forbidden]]))
                ->assertSessionHasErrors('abilities.1');
            $this->assertDatabaseMissing('users', ['username' => $username]);

            $this->actingAs($actor)->put(route('users.update', $target->id), $this->form(['username' => $target->username, 'abilities' => ['records.view', $forbidden]]))
                ->assertSessionHasErrors('abilities.1');
            $this->assertSame(['records.view'], $this->abilitiesOf($target));
            $this->assertSame($target->name, $target->fresh()->name);
        }

        // المدير العام يمنح أي صلاحية معرّفة، ولا يمنح غير المعرّفة
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->put(route('users.update', $target->id), $this->form(['username' => $target->username, 'abilities' => ['made.up']]))->assertSessionHasErrors('abilities.0');
        $this->actingAs($admin)->put(route('users.update', $target->id), $this->form(['username' => $target->username, 'abilities' => ['records.financial']]))->assertSessionHasNoErrors();
        $this->assertSame(['records.financial'], $this->abilitiesOf($target));
    }

    public function test_form_disables_abilities_the_actor_does_not_own(): void
    {
        $actor = $this->makeUser(self::MANAGER);
        $target = $this->makeUser(['records.view']);

        foreach ([route('users.create'), route('users.edit', $target->id)] as $url) {
            $html = $this->actingAs($actor)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('disabled', $this->checkbox($html, 'records.financial'));
            $this->assertStringNotContainsString('disabled', $this->checkbox($html, 'records.view'));

            $html = $this->actingAs($this->makeSuperAdmin())->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('disabled', $this->checkbox($html, 'records.financial'));
        }
    }

    public function test_branch_user_is_limited_to_own_branch(): void
    {
        $own = Branch::create(['name' => 'فرع '.Str::random(8)]);
        $other = Branch::create(['name' => 'فرع '.Str::random(8)]);
        $actor = $this->makeUser(self::MANAGER, ['branch_id' => $own->id]);
        $colleague = $this->makeUser([], ['branch_id' => $own->id, 'name' => 'زميل الفرع']);
        $stranger = $this->makeUser([], ['branch_id' => $other->id, 'name' => 'مستخدم فرع آخر']);
        $headOffice = $this->makeUser([], ['name' => 'مستخدم بلا فرع']);

        $this->actingAs($actor)->get(route('users.index'))->assertOk()
            ->assertSee('زميل الفرع')->assertDontSee('مستخدم فرع آخر')->assertDontSee('مستخدم بلا فرع');
        $this->assertCannotManage($actor, $stranger);
        $this->assertCannotManage($actor, $headOffice);

        foreach (['', $other->id] as $branchId) {
            $username = 'new_'.Str::random(10);
            $this->actingAs($actor)->post(route('users.store'), $this->form(['username' => $username, 'password' => 'secret-1', 'confirm_password' => 'secret-1', 'branch_id' => $branchId]))
                ->assertSessionHasErrors('branch_id');
            $this->assertDatabaseMissing('users', ['username' => $username]);

            $this->actingAs($actor)->put(route('users.update', $colleague->id), $this->form(['username' => $colleague->username, 'branch_id' => $branchId]))
                ->assertSessionHasErrors('branch_id');
            $this->assertSame($own->id, (int) $colleague->fresh()->branch_id);
        }

        $this->actingAs($actor)->put(route('users.update', $colleague->id), $this->form(['username' => $colleague->username, 'branch_id' => $own->id]))->assertSessionHasNoErrors();
        $this->assertSame('اسم من النموذج', $colleague->fresh()->name);

        $form = $this->actingAs($actor)->get(route('users.create'))->assertOk()->getContent();
        $this->assertStringNotContainsString($other->name, $form);
        $this->assertStringContainsString($own->name, $form);
    }

    public function test_buttons_follow_the_same_rules(): void
    {
        $actor = $this->makeUser(self::MANAGER);
        $manageable = $this->makeUser(['records.view']);
        $higher = $this->makeUser(['records.financial']);
        $admin = $this->makeSuperAdmin();

        $html = $this->actingAs($actor)->get(route('users.index'))->assertOk()->getContent();

        $this->assertStringContainsString('href="'.route('users.edit', $manageable->id).'"', $html);
        $this->assertStringContainsString('action="'.route('users.destroy', $manageable->id).'"', $html);
        foreach ([$higher, $admin] as $user) {
            $this->assertStringNotContainsString('href="'.route('users.edit', $user->id).'"', $html);
            $this->assertStringNotContainsString('action="'.route('users.destroy', $user->id).'"', $html);
        }
        // يعدّل نفسه ولا يحذفها
        $this->assertStringContainsString('href="'.route('users.edit', $actor->id).'"', $html);
        $this->assertStringNotContainsString('action="'.route('users.destroy', $actor->id).'"', $html);
    }

    private function assertCannotManage(User $actor, User $target): void
    {
        $this->actingAs($actor)->get(route('users.edit', $target->id))->assertForbidden();
        $this->actingAs($actor)->put(route('users.update', $target->id), $this->form(['username' => $target->username, 'password' => 'taken-over', 'branch_id' => $actor->branch_id]))->assertForbidden();
        $this->actingAs($actor)->delete(route('users.destroy', $target->id))->assertForbidden();

        $fresh = $target->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($target->name, $fresh->name);
        $this->assertSame($target->password, $fresh->password);
    }

    private function form(array $data): array
    {
        return $data + ['name' => 'اسم من النموذج', 'email' => '', 'branch_id' => '', 'column_profile_id' => ''];
    }

    private function abilitiesOf(User $user): array
    {
        return $user->roles()->orderBy('role_name')->pluck('role_name')->all();
    }

    private function checkbox(string $html, string $ability): string
    {
        $this->assertSame(1, preg_match('/<input type="checkbox" name="abilities\[\]" id="ability-'.preg_quote($ability, '/').'"[^>]*>/', $html, $match), $ability);

        return $match[0];
    }
}
