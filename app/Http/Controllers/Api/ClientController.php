<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Services\CatalogCache;
use App\Services\ClientService;
use Illuminate\Http\Request;
use App\Http\Requests\ClientRequest;
use Illuminate\Support\Facades\File;

class ClientController extends Controller
{
    public function __construct(private ClientService $service) {}

    /**
     * Lightweight endpoint for client dropdown selects.
     */
    public function options(Request $request)
    {
        $withGroupLinks = $request->boolean('with_group_links');
        $columns = ['id', 'name'];
        if ($withGroupLinks) {
            $columns[] = 'group_links';
        }

        $clients = CatalogCache::rememberVersioned(
            CatalogCache::DOMAIN_CLIENTS_OPTIONS,
            'gl' . ($withGroupLinks ? 1 : 0),
            600,
            fn () => Client::query()
                ->active()
                ->select($columns)
                ->orderBy('name')
                ->get()
                ->each
                ->makeHidden('logo_url')
                ->toArray()
        );

        return response()->json([
            'status' => 'success',
            'data' => $clients,
        ]);
    }

    // عرض كل العملاء مع جهات الاتصال وروابط درايف الخاصة بهم
    public function index(Request $request)
    {
        $perPage = min(100, max(5, (int)$request->input('per_page', 15)));
        $clients = Client::active()->with([
            'contacts:id,client_id,contact_name,contact_method,contact_details',
            'driveLinks:id,client_id,title,url',
            'salesRep:id,name,email,work_type,commission_type,commission_rate'
        ])
        ->orderBy('id', 'desc')
        ->paginate($perPage);

        return response()->json($clients);
    }

    // إضافة عميل جديد
    public function store(ClientRequest $request)
    {
        // $request->validated() ستمرر ملف اللوجو تلقائياً للسيرفيس
        $client = $this->service->createClient($request->validated());

        return response()->json([
            'message' => 'تم إضافة العميل بنجاح',
            'data' => $client
        ], 201);
    }

    // تعديل بيانات عميل
    public function update(ClientRequest $request, Client $client)
    {
        $updatedClient = $this->service->updateClient($client, $request->validated());

        return response()->json([
            'message' => 'تم تعديل العميل بنجاح',
            'data' => $updatedClient
        ]);
    }

    // حذف العميل
    public function destroy(Client $client)
    {
        $client->delete();
        return response()->json(['message' => 'تم حذف العميل بنجاح']);
    }
}