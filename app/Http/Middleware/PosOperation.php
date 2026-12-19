<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PosOperation
{
    public function handle(Request $request, Closure $next)
    {
        $id = $request->header('X-Operation-Id');
        if (! $id || $request->isMethod('GET') || ! $request->is(
            'api/clients', 'api/clients/*', 'api/orders', 'api/orders/*/payments', 'api/shoes/*', 'api/cleaning-sessions/*/status'
        )) {
            return $next($request);
        }

        abort_unless(Str::isUuid($id), 422, 'Invalid operation identifier.');
        $user = $request->user()->id;
        abort_unless((string) $user === $request->header('X-Operator-Id'), 403, 'Sign in as the original operator.');
        $endpoint = $request->method().' '.$request->path();
        if ($request->hasHeader('X-Recorded-At')) {
            $time = validator(['time' => $request->header('X-Recorded-At')], [
                'time' => ['required', 'date', 'before_or_equal:+10 minutes'],
            ])->validate()['time'];
            $request->attributes->set('recorded_at', \Illuminate\Support\Carbon::parse($time)->setTimezone(config('app.timezone')));
        }

        // Reserve the key and commit the business change together, including on a lost response.
        return DB::transaction(function () use ($request, $next, $id, $user, $endpoint) {
            $created = DB::table('pos_operations')->insertOrIgnore([
                'id' => $id, 'endpoint' => $endpoint, 'user_id' => $user, 'created_at' => now(),
            ]);
            $row = DB::table('pos_operations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && $row->user_id == $user && $row->endpoint === $endpoint, 409, 'Operation mismatch.');
            if (! $created) {
                return response()->json(json_decode($row->result), 200, ['X-Replayed' => '1']);
            }

            $response = $next($request);
            if (! $response->isSuccessful()) {
                DB::table('pos_operations')->where('id', $id)->delete();

                return $response;
            }
            // Replay only needs the assigned identifiers, not a duplicate copy of customer data.
            $body = json_decode($response->getContent(), true);
            $result = ['id' => $body['id'] ?? null];
            foreach (['shoes', 'cleaning_sessions'] as $key) {
                if (isset($body[$key])) {
                    $result[$key] = array_map(fn ($item) => array_intersect_key($item, ['id' => true, 'shoe_id' => true]), $body[$key]);
                }
            }
            DB::table('pos_operations')->where('id', $id)->update([
                'result' => json_encode($result),
                'order_id' => $request->is('api/orders') ? $result['id'] : null,
            ]);

            return $response;
        });
    }
}
