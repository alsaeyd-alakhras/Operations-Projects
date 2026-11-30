<?php

namespace App\Http\Controllers;

use App\Models\Doctor;
use App\Models\Logs;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** صفحة أطباء يافا والدمج (خطة 2.3). لا شيء هنا يكتب في records. */
class DoctorController extends Controller
{
    use AuthorizesRequests;

    private const MESSAGES = [
        'name.required' => 'اسم الطبيب مطلوب',
        'name.string' => 'اسم الطبيب غير صالح',
        'name.max' => 'اسم الطبيب أطول من 255 حرفاً',
        'remove_aliases.array' => 'الصيغ المحددة غير صالحة',
        'remove_aliases.*.string' => 'الصيغ المحددة غير صالحة',
        'source_id.required' => 'حدد الطبيب المراد دمجه',
        'source_id.integer' => 'الطبيب المراد دمجه غير صالح',
        'source_id.exists' => 'الطبيب المراد دمجه غير موجود، ربما حُذف أو دُمج من قبل',
        'target_id.required' => 'اختر الطبيب الذي تريد الدمج فيه',
        'target_id.integer' => 'الطبيب المختار للدمج فيه غير صالح',
        'target_id.exists' => 'الطبيب المختار للدمج فيه غير موجود، ربما حُذف أو دُمج من قبل',
        'target_id.different' => 'لا يمكن دمج الطبيب في نفسه',
    ];

    public function index()
    {
        $this->authorize('view', Doctor::class);
        $doctors = Doctor::orderBy('name')->get();
        $usage = Doctor::usageCounts();

        return view('dashboard.doctors.index', compact('doctors', 'usage'));
    }

    public function create()
    {
        $this->authorize('create', Doctor::class);
        $doctor = new Doctor();

        return view('dashboard.doctors.create', compact('doctor'));
    }

    public function store(Request $request)
    {
        $this->authorize('create', Doctor::class);
        $name = $this->validatedName($request);
        $this->ensureNameIsFree($name);

        $doctor = $this->saveUnique(fn () => Doctor::create(['name' => $name, 'created_by' => $request->user()->id]), $name);
        $this->log($request, 'create', 'تم اضافة طبيب جديد [ '.$this->short($doctor->name).' ]');

        return redirect()->route('doctors.index')->with('success', 'تم اضافة الطبيب بنجاح');
    }

    public function edit(Doctor $doctor)
    {
        $this->authorize('update', Doctor::class);

        return view('dashboard.doctors.edit', compact('doctor'));
    }

    public function update(Request $request, Doctor $doctor)
    {
        $this->authorize('update', Doctor::class);
        $name = $this->validatedName($request);
        $removed = $request->validate([
            'remove_aliases' => 'nullable|array',
            'remove_aliases.*' => 'string',
        ], self::MESSAGES)['remove_aliases'] ?? [];
        $this->ensureNameIsFree($name, $doctor);

        $oldName = $doctor->name;
        $aliases = array_diff($doctor->aliases ?? [], $removed);
        // الاسم القديم مكتوب في سجلات سابقة: يبقى صيغة للطبيب حتى لا يخرج من العدد والإحصائيات
        if (Doctor::normalize($oldName) !== Doctor::normalize($name)) {
            $aliases[] = $oldName;
        }
        $doctor->name = $name;
        $doctor->aliases = array_values(array_diff(array_unique($aliases), [$name]));
        $this->saveUnique(fn () => $doctor->save(), $name);
        $this->log($request, 'update', 'تم تعديل الطبيب [ '.$this->short($oldName).' ] الى [ '.$this->short($name).' ]');

        return redirect()->route('doctors.index')->with('success', 'تم تعديل الطبيب بنجاح');
    }

    public function destroy(Request $request, Doctor $doctor)
    {
        $this->authorize('delete', Doctor::class);
        $doctor->delete();
        $this->log($request, 'delete', 'تم حذف الطبيب [ '.$this->short($doctor->name).' ]');

        return redirect()->route('doctors.index')->with('success', 'تم حذف الطبيب من القائمة، والسجلات لم تتغير');
    }

    /** دمج طبيب (source_id) في آخر (target_id). */
    public function merge(Request $request)
    {
        $this->authorize('update', Doctor::class);
        $data = $request->validate([
            'source_id' => 'required|integer|exists:doctors,id',
            'target_id' => 'required|integer|different:source_id|exists:doctors,id',
        ], self::MESSAGES);

        $source = Doctor::findOrFail($data['source_id']);
        $target = $source->mergeInto(Doctor::findOrFail($data['target_id']));
        $this->log($request, 'update', 'تم دمج الطبيب [ '.$this->short($source->name).' ] في [ '.$this->short($target->name).' ]');

        return redirect()->route('doctors.index')->with('success', 'تم دمج «'.$source->name.'» في «'.$target->name.'»');
    }

    /** الاسم بعد حذف الفراغات الزائدة واللقب. */
    private function validatedName(Request $request): string
    {
        $data = $request->validate(['name' => 'required|string|max:255'], self::MESSAGES);
        $name = Doctor::cleanName($data['name']);

        if (Doctor::normalize($name) === '') {
            throw ValidationException::withMessages(['name' => 'اكتب اسم الطبيب وليس اللقب فقط']);
        }

        return $name;
    }

    /** الاسم لا يطابق طبيباً آخر باسمه ولا بإحدى صيغه المدمجة. */
    private function ensureNameIsFree(string $name, ?Doctor $current = null): void
    {
        $other = Doctor::findByName($name);
        if (! $other || $current?->is($other)) {
            return;
        }

        $message = 'هذا الاسم مستخدم للطبيب «'.$other->name.'»';
        if ($current) {
            $message .= '. إذا كانا طبيباً واحداً استخدم زر الدمج';
        }

        throw ValidationException::withMessages(['name' => $message]);
    }

    /** إضافة نفس الاسم في اللحظة نفسها: الفهرس الفريد يرفضها فترجع رسالة بدل خطأ. */
    private function saveUnique(callable $save, string $name): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'هذا الاسم «'.$name.'» موجود من قبل']);
        }
    }

    private function short(string $name): string
    {
        return Str::limit($name, 90);
    }

    private function log(Request $request, string $type, string $message): void
    {
        Logs::create([
            'type' => $type,
            'message' => $message,
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
        ]);
    }
}
