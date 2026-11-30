<?php

namespace App\Http\Controllers;


use App\Http\Controllers\Controller;
use App\Models\ColumnProfile;
use App\Models\RoleUser;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    use AuthorizesRequests;
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $this->authorize('view', User::class);
        $actor = $request->user();
        $users = User::with(['branch', 'columnProfile', 'roles'])
            ->when($actor->isBranchUser() && ! $actor->super_admin, fn ($query) => $query->where('branch_id', $actor->branch_id))
            ->paginate(10);
        return view('dashboard.users.index', compact('users'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $this->authorize('create', User::class);
        $user = new User();
        return view('dashboard.users.create', compact('user'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $this->authorize('create', User::class);

        $request->validate($this->accessRules($request) + [
            'name' => 'required',
            'username' => 'required|string|unique:users,username',
            'column_profile_id' => 'nullable|exists:column_profiles,id',
            'password' => 'required|same:confirm_password',
            'confirm_password' => 'required|same:password',
        ], $this->accessMessages() + [
            'password.same' => 'كلمة المرور غير متطابقة',
            'confirm_password.same' => 'كلمة المرور غير متطابقة',
        ]);
        $this->guardAccessGrant($request);
        DB::beginTransaction();
        try{
            $user = User::create($this->userData($request) + ['password' => $request->password]);
            foreach (array_unique($request->abilities ?? []) as $role) {
                RoleUser::create([
                    'role_name' => $role,
                    'user_id' => $user->id,
                    'ability' => 'allow',
                ]);
            }
            DB::commit();
        }catch(\Exception $e){
            DB::rollBack();
            return redirect()->back()->with('error', $e->getMessage());
        }
        return redirect()->route('users.index')->with('success', 'تم اضافة مستخدم جديد');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, User $user)
    {
        $this->authorize('update', User::class);
        $this->authorizeTarget($request, $user);
        $btn_label = "تعديل";
        return view('dashboard.users.edit', compact('user', 'btn_label'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, User $user)
    {
        $this->authorize('update', User::class);
        $this->authorizeTarget($request, $user);
        $request->validate($this->accessRules($request) + [
            'name' => 'required',
            'username' => 'required|string|unique:users,username,'.$user->id,
            'column_profile_id' => 'nullable|exists:column_profiles,id',
        ], $this->accessMessages());
        $this->guardAccessGrant($request, $user);
        DB::beginTransaction();
        try{
            // كلمة المرور الفارغة تبقي القديمة
            $user->update($this->userData($request) + ($request->filled('password') ? ['password' => $request->password] : []));
            if ($request->abilities != null) {
                $role_old = RoleUser::where('user_id', $user->id)->pluck('role_name')->toArray();
                $role_new = $request->abilities;
                foreach ($role_old as $role) {
                    if (!in_array($role, $role_new)) {
                        RoleUser::where('user_id', $user->id)->where('role_name', $role)->delete();
                    }
                }
                foreach ($role_new as $role) {
                    $role_f = RoleUser::where('user_id', $user->id)->where('role_name', $role)->first();
                    if ($role_f == null) {
                        RoleUser::create([
                            'role_name' => $role,
                            'user_id' => $user->id,
                            'ability' => 'allow',
                        ]);
                    }else{
                        $role_f->update(['ability' => 'allow']);
                    }
                }
            }else{
                RoleUser::where('user_id', $user->id)->delete();
            }
            DB::commit();
        }catch(\Exception $e){
            DB::rollBack();
            throw $e;
        }
        return redirect()->route('users.index')->with('success', 'تم تعديل المستخدم');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, User $user)
    {
        $this->authorize('delete', User::class);
        abort_if($user->is($request->user()), 403, 'لا يمكنك حذف حسابك');
        $this->authorizeTarget($request, $user);
        $user->delete();
        return redirect()->route('users.index')->with('success', 'تم حذف المستخدم');
    }

    private function authorizeTarget(Request $request, User $target): void
    {
        abort_unless($request->user()->canManageUser($target), 403);
    }

    /**
     * غير المدير العام: لا يغير فرعه ولا ملف أعمدته، ولا يمنح غيره (بالفرع أو الملف) أعمدة أوسع من أعمدته.
     */
    private function guardAccessGrant(Request $request, ?User $target = null): void
    {
        $actor = $request->user();
        if ($actor->super_admin) {
            return;
        }
        $data = $this->userData($request);
        $branchChanged = ! $target || (int) $data['branch_id'] !== (int) $target->branch_id;
        $profileChanged = ! $target || (int) $data['column_profile_id'] !== (int) $target->column_profile_id;
        if (! $branchChanged && ! $profileChanged) {
            return;
        }

        if ($target?->is($actor)) {
            throw ValidationException::withMessages(array_filter([
                'branch_id' => $branchChanged ? 'لا يمكنك تغيير فرعك' : null,
                'column_profile_id' => $profileChanged ? 'لا يمكنك تغيير ملف أعمدتك' : null,
            ]));
        }

        $profile = $data['column_profile_id'] ? ColumnProfile::find($data['column_profile_id']) : null;
        if (! $actor->viewCovers(User::recordColumnsFor($data['branch_id'] !== null, $profile))) {
            throw ValidationException::withMessages(['column_profile_id' => 'لا يمكنك منح عرض أعمدة أوسع من عرضك']);
        }
    }

    /** الحقول المقبولة من النموذج فقط (super_admin لا يُقبل أبداً)؛ كلمة المرور تُضاف في مكانها. */
    private function userData(Request $request): array
    {
        return [
            'name' => $request->name,
            'username' => $request->username,
            'email' => $request->email,
            'branch_id' => $request->branch_id ?: null,
            'column_profile_id' => $request->column_profile_id ?: null,
        ];
    }

    /** قيود الفرع والصلاحيات: مستخدم الفرع محصور بفرعه، ولا يمنح أحد صلاحية لا يملكها. */
    private function accessRules(Request $request): array
    {
        $actor = $request->user();

        return [
            'branch_id' => $actor->isBranchUser() && ! $actor->super_admin
                ? ['required', Rule::in([$actor->branch_id])]
                : ['nullable', 'exists:branches,id'],
            'abilities' => ['nullable', 'array'],
            'abilities.*' => [Rule::in($actor->ownedAbilities())],
        ];
    }

    private function accessMessages(): array
    {
        return [
            'branch_id.required' => 'يمكنك إدارة مستخدمي فرعك فقط',
            'branch_id.in' => 'يمكنك إدارة مستخدمي فرعك فقط',
            'abilities.*.in' => 'لا يمكنك منح صلاحية لا تملكها',
        ];
    }
}
