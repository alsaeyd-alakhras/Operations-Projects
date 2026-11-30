@push('styles')
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/admin-pages.css') }}">
    <script>
        try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
    </script>
@endpush
@php
    // نفس قيود السيرفر: لا يمنح المستخدم إلا صلاحياته، ومستخدم الفرع محصور بفرعه
    $actor = auth()->user();
    $grantable = $actor->ownedAbilities();
    $ownBranchOnly = $actor->isBranchUser() && ! $actor->super_admin;
    // لا يغير المستخدم فرعه ولا ملف أعمدته (عدا المدير العام)
    $ownAccessLocked = $user->exists && $user->is($actor) && ! $actor->super_admin;
@endphp
<div class="rec-form rec-form--page">
    <div class="rec-form__body">
        <section class="rec-section">
            <h6 class="rec-section__title">بيانات المستخدم</h6>
            <div class="row">
                <div class="form-group col-md-4">
                    <x-form.input label="الاسم" :value="$user->name"  name="name" placeholder="محمد ...." required autofocus/>
                </div>
                <div class="form-group col-md-4">
                    <x-form.input label="اسم المستخدم" :value="$user->username"  name="username" placeholder="username" required/>
                </div>
                <div class="form-group col-md-4">
                    <x-form.input type="email" label="البريد الالكتروني" :value="$user->email"  name="email" placeholder="example@gmail.com"/>
                </div>
                <div class="form-group col-md-4">
                    @if (isset($btn_label))
                    <x-form.input type="password" label="كلمة المرور" name="password" placeholder="****"  />
                    @else
                    <x-form.input type="password" label="كلمة المرور" name="password" placeholder="****" required />
                    @endif
                </div>

                @if (!isset($btn_label))
                <div class="form-group col-md-4">
                    <x-form.input type="password" label="تأكيد كلمة المرور"  name="confirm_password" placeholder="****" required/>
                </div>
                @endif

                <div class="form-group col-md-4">
                    <label for="branch_id">الفرع</label>
                    @if ($ownAccessLocked)
                        <input type="hidden" name="branch_id" value="{{ $user->branch_id }}">
                    @endif
                    <select name="branch_id" id="branch_id" class="form-control" @disabled($ownAccessLocked)>
                        @unless ($ownBranchOnly)
                        <option value="">بدون فرع (مستخدم عادي)</option>
                        @endunless
                        @foreach (\App\Models\Branch::when($ownBranchOnly, fn ($query) => $query->whereKey($actor->branch_id))->orderBy('name')->get() as $branch)
                            <option value="{{ $branch->id }}" @selected(old('branch_id', $user->branch_id) == $branch->id)>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                    @error('branch_id')<small class="text-danger">{{ $message }}</small>@enderror
                </div>

                <div class="form-group col-md-4">
                    <label for="column_profile_id">ملف الأعمدة</label>
                    @if ($ownAccessLocked)
                        <input type="hidden" name="column_profile_id" value="{{ $user->column_profile_id }}">
                    @endif
                    <select name="column_profile_id" id="column_profile_id" class="form-control" @disabled($ownAccessLocked)>
                        <option value="">بدون ملف (كل الأعمدة)</option>
                        @foreach (\Illuminate\Support\Facades\Schema::hasTable('column_profiles') ? \App\Models\ColumnProfile::orderBy('name')->get() : [] as $profile)
                            <option value="{{ $profile->id }}" @selected(old('column_profile_id', $user->column_profile_id) == $profile->id)>{{ $profile->name }}{{ $profile->restricted ? ' (مقيّد)' : '' }}</option>
                        @endforeach
                    </select>
                    @error('column_profile_id')<small class="text-danger">{{ $message }}</small>@enderror
                </div>
            </div>
        </section>
        <section class="rec-section">
            <h6 class="rec-section__title">الصلاحيات</h6>
            @if ($errors->has('abilities.*'))
                <small class="text-danger d-block mb-2">{{ $errors->first('abilities.*') }}</small>
            @endif
            <div id="user-roles" class="rec-perms">
                @php $userAbilities = $user->roles()->pluck('role_name')->toArray(); @endphp
                @foreach (app('abilities') as $abilities_name => $ability_array)
                    <div class="rec-perm-group">
                        <h6 class="rec-perm-group__title">{{$ability_array['name']}}</h6>
                        @foreach ($ability_array as $ability_name => $ability)
                            @if ($ability_name != 'name')
                            <label class="rec-perm" for="ability-{{$abilities_name . '.' . $ability_name}}">
                                <input type="checkbox" name="abilities[]" id="ability-{{$abilities_name . '.' . $ability_name}}" value="{{$abilities_name . '.' . $ability_name}}" @checked(in_array($abilities_name . '.' . $ability_name, $userAbilities)) @disabled(! in_array($abilities_name . '.' . $ability_name, $grantable))>
                                {{$ability}}
                            </label>
                            @endif
                        @endforeach
                    </div>
                @endforeach
            </div>
        </section>
    </div>
    <div class="rec-form__foot">
        <a href="{{ route('users.index') }}" class="rec-btn"><i class="fe fe-x"></i> إلغاء</a>
        <button type="submit" class="rec-btn rec-btn--primary">
            <i class="fe fe-check"></i> {{$btn_label ?? ($user->exists ? 'حفظ التعديلات' : 'أضف')}}
        </button>
    </div>
</div>
