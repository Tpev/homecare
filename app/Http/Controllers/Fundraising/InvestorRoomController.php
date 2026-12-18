<?php

namespace App\Http\Controllers\Fundraising;

use App\Services\Fundraising\FundraisingStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class InvestorRoomController
{
    // Extensionless URLs reach Laravel even when Nginx serves .js and .css only from public/.
    private const ASSETS = [
        'styles' => 'styles.css',
        'overview-style' => 'overview.css',
        'app' => 'app.js',
        'model' => 'model.js',
        'content' => 'content.js',
        'room' => 'room.js',
        'ui' => 'ui.js',
        'overview' => 'overview.js',
    ];

    public function __construct(private FundraisingStore $store) {}

    public function room(Request $request, string $roundId): View
    {
        $status = $this->store->roundStatus($roundId);
        abort_if($status === 'draft', 404);
        $investorId = $request->session()->get("fundraising.investors.{$roundId}");
        $investorStatus = $investorId ? $this->store->investorStatus($roundId, $investorId) : null;

        if ($investorStatus !== 'approved') {
            return view('investors.access', compact('roundId', 'status', 'investorStatus'));
        }

        return view('investors.room', [
            'roundId' => $roundId,
            'state' => $this->store->investorState($roundId, $investorId),
        ]);
    }

    public function action(Request $request, string $roundId): JsonResponse
    {
        $investorId = $request->session()->get("fundraising.investors.{$roundId}");
        abort_unless($investorId, 403);
        $this->store->investorAction($roundId, $investorId, $request->only(['type', 'amount', 'note', 'text']));

        return response()->json($this->store->investorState($roundId, $investorId));
    }

    public function manage(): View
    {
        return view('investors.room', [
            'roundId' => null,
            'state' => $this->store->founderState(),
        ]);
    }

    public function managementAction(Request $request): JsonResponse
    {
        $this->store->founderAction($request->all());

        return response()->json($this->store->founderState());
    }

    public function asset(Request $request, string $roundId, string $file): Response
    {
        abort_unless(isset(self::ASSETS[$file]), 404);
        if ($file !== 'styles') {
            $investorId = $request->session()->get("fundraising.investors.{$roundId}");
            abort_unless($investorId && $this->store->investorStatus($roundId, $investorId) === 'approved'
                && $this->store->roundStatus($roundId) !== 'draft', 403);
        }

        return $this->assetResponse(self::ASSETS[$file]);
    }

    public function managementAsset(string $file): Response
    {
        $assets = self::ASSETS + ['founder' => 'founder.js'];
        abort_unless(isset($assets[$file]), 404);

        return $this->assetResponse($assets[$file]);
    }

    private function assetResponse(string $file): Response
    {
        $type = str_ends_with($file, '.css') ? 'text/css' : 'text/javascript';

        return response(file_get_contents(resource_path('investors/'.$file)), 200, [
            'Content-Type' => $type.'; charset=utf-8',
        ]);
    }
}
