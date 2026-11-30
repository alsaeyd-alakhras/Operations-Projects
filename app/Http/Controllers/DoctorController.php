<?php

namespace App\Http\Controllers;

use App\Models\Doctor;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

/** صفحة أطباء يافا والدمج (خطة 2.3). لم تُنفذ بعد. */
class DoctorController extends Controller
{
    use AuthorizesRequests;

    public function index()
    {
        abort(501);
    }

    public function create()
    {
        abort(501);
    }

    public function store()
    {
        abort(501);
    }

    public function edit(Doctor $doctor)
    {
        abort(501);
    }

    public function update(Doctor $doctor)
    {
        abort(501);
    }

    public function destroy(Doctor $doctor)
    {
        abort(501);
    }

    public function merge()
    {
        abort(501);
    }
}
