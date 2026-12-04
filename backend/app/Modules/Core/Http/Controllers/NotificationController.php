<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Cursor;
use App\Modules\Core\Support\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Notifications in-app de l'utilisateur connecté (US-109) : liste paginée
 * des plus récentes, compteur des non lues, lecture unitaire ou globale.
 * Chacun ne voit que ses propres notifications.
 */
class NotificationController
{
    /** GET /notifications?unread=1&category=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unread' => ['nullable', 'boolean'],
            'category' => ['nullable', Rule::in(Notifier::CATEGORIES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = $this->userId($request);
        $limit = (int) ($data['limit'] ?? 30);
        $before = Cursor::decode($data['cursor'] ?? null);

        $query = DB::table('notifications')->where('user_id', $userId);
        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }
        if (isset($data['category'])) {
            $query->where('category', $data['category']);
        }
        if ($before > 0) {
            $query->where('id', '<', $before);
        }
        $rows = $query->orderByDesc('id')->limit($limit + 1)
            ->get(['id', 'category', 'severity', 'template_key', 'title', 'body', 'link', 'read_at', 'created_at']);
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($n) => [
                'id' => (int) $n->id, 'category' => $n->category, 'severity' => $n->severity, 'template_key' => $n->template_key,
                'title' => $n->title, 'body' => $n->body, 'link' => $n->link, 'read_at' => $n->read_at, 'created_at' => $n->created_at,
            ])->values(),
            'unread_count' => $this->unread($userId),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
        ]);
    }

    /** GET /notifications/unread-count : pour la cloche de l'en-tête. */
    public function count(Request $request): JsonResponse
    {
        return response()->json(['unread_count' => $this->unread($this->userId($request))]);
    }

    /** POST /notifications/{id}/read */
    public function read(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        $updated = DB::table('notifications')->where(['id' => $id, 'user_id' => $userId])->whereNull('read_at')->update(['read_at' => now()]);
        if ($updated === 0 && ! DB::table('notifications')->where(['id' => $id, 'user_id' => $userId])->exists()) {
            throw new ApiProblem('INTROUVABLE', 404);
        }

        return response()->json(['data' => ['unread_count' => $this->unread($userId)]]);
    }

    /** POST /notifications/read-all */
    public function readAll(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $marked = DB::table('notifications')->where('user_id', $userId)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['marked' => $marked, 'unread_count' => 0]]);
    }

    private function unread(int $userId): int
    {
        return DB::table('notifications')->where('user_id', $userId)->whereNull('read_at')->count();
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
