<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CodeSuppression;
use Illuminate\Http\Request;

class CodeSuppressionController extends Controller
{
    public function update(Request $request)
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $data = $request->validate([
            'ancien_code'   => ['required', 'string'],
            'nouveau_code'  => ['required', 'string', 'min:4', 'max:50'],
        ]);

        abort_unless(CodeSuppression::verifier($data['ancien_code']), 422, 'Code actuel incorrect.');

        CodeSuppression::definir($data['nouveau_code'], $request->user()->name);

        return response()->json(['message' => 'Code de suppression mis a jour.']);
    }
}
