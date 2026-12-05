<?php

namespace App\Http\Controllers;

use App\Models\StudyType;
use App\Models\Payer;
use App\Models\User;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Anesthesiologist;
use App\Models\Equipment;
use App\Models\Nurse;
use App\Models\OperatingRoom;
use App\Models\PriceList;
use App\Models\Surgeon;
use App\Enums\UserRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

class CatalogController extends Controller
{
    /**
     * Display listings of all catalogs.
     */
    public function index(Request $request): Response
    {
        // Acceso por gate de pantalla (matriz 2026-06-18): Admin + Administrativo + Capturista.
        // Antes estaba forzado a ADMIN, lo que bloqueaba a Administrativo aunque la ruta lo permitía.
        abort_unless(Auth::user()->can('gestionar-catalogos'), 403);

        $studyTypes = StudyType::with(['modality', 'prices', 'materials:id,name'])->orderBy('name')->get();
        // Catálogo de insumos para el editor de BOM (material necesario por servicio).
        $materials = \App\Models\Material::where('active', true)->orderBy('name')->get(['id', 'name']);
        $payers = Payer::orderBy('name')->get();
        $users = User::with('branch')->orderBy('name')->get();
        $modalities = Modality::all();
        $branches = Branch::all();
        // Scoping por unidad: servicios/convenios/insumos son catálogo GLOBAL; equipos, quirófanos
        // y personal quirúrgico son recursos POR UNIDAD → casados a la unidad del usuario si no ve todas.
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));
        // Equipos/salas (recursos de la agenda): se administran aquí en Catálogos.
        $equipment = Equipment::with(['branch:id,name', 'modality:id,name,code'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('sort_order')->orderBy('name')->get();
        // Quirófanos (recursos de la AgendaQX) — solo si el módulo está activo.
        $quirofanoEnabled = (bool) \App\Models\Setting::get('quirofano_enabled', false);
        $operatingRooms = $quirofanoEnabled
            ? OperatingRoom::with('branch:id,name')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('sort_order')->orderBy('name')->get()
            : collect();
        // Personal quirúrgico (catálogos separados) — solo si el módulo está activo. branch_id nullable
        // (personal sin unidad = compartido): se muestra el de la unidad + los sin unidad.
        $staffScope = fn ($q) => $branchId ? $q->where(fn ($w) => $w->where('branch_id', $branchId)->orWhereNull('branch_id')) : $q;
        $doctors = \App\Models\Doctor::orderBy('name')->get(['id', 'name', 'professional_id', 'specialty', 'active', 'signature_path']);
        $surgeons = $quirofanoEnabled ? $staffScope(Surgeon::with('branch:id,name', 'user:id,name'))->orderBy('name')->get() : collect();
        $anesthesiologists = $quirofanoEnabled ? $staffScope(Anesthesiologist::with('branch:id,name', 'user:id,name'))->orderBy('name')->get() : collect();
        $nurses = $quirofanoEnabled ? $staffScope(Nurse::with('branch:id,name', 'user:id,name'))->orderBy('name')->get() : collect();

        // Let's structure pricing map: [study_type_id][payer_id] = price
        $pricesMap = [];
        $prices = PriceList::all();
        foreach ($prices as $p) {
            $pricesMap[$p->study_type_id][$p->payer_id] = (float) $p->price;
        }

        // Determine active tab based on route path
        $path = $request->path();
        $initialTab = 'services';
        if ($path === 'dependencias') {
            $initialTab = 'payers';
        } elseif ($path === 'u') {
            $initialTab = 'users';
        }

        return Inertia::render('Catalogs', [
            'studyTypes' => $studyTypes,
            'materials' => $materials,
            'payers' => $payers,
            'users' => $users,
            'modalities' => $modalities,
            'branches' => $branches,
            'equipment' => $equipment,
            'operatingRooms' => $operatingRooms,
            'doctors' => $doctors,
            'surgeons' => $surgeons,
            'anesthesiologists' => $anesthesiologists,
            'nurses' => $nurses,
            'quirofanoEnabled' => $quirofanoEnabled,
            'pricesMap' => $pricesMap,
            'initialTab' => $initialTab,
            'roles' => collect(UserRole::cases())->map(fn($role) => [
                'value' => $role->value,
                'label' => $role->label()
            ]),
            // Flash de sesión: Catalogs.vue ya esperaba estas props pero no se enviaban.
            'successMessage' => session('success'),
            'errorMessage' => session('error'),
        ]);
    }

    /**
     * Store or update a service (study type) and its prices.
     */
    public function storeService(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:study_types,id',
            'name' => 'required|string|max:255',
            'modality_id' => 'required|exists:modalities,id',
            'is_interpretable' => 'required|boolean',
            'active' => 'required|boolean',
            'prices' => 'nullable|array', // Format: [payer_id => price_value]
            // BOM de insumos: [{material_id, quantity}]
            'materials' => 'nullable|array',
            'materials.*.material_id' => 'required|exists:materials,id',
            'materials.*.quantity' => 'required|numeric|min:0.01',
        ]);

        DB::transaction(function () use ($request) {
            $studyType = StudyType::updateOrCreate(
                ['id' => $request->id],
                [
                    'name' => $request->name,
                    'modality_id' => $request->modality_id,
                    'is_interpretable' => $request->is_interpretable,
                    'active' => $request->active,
                ]
            );

            if ($request->has('prices')) {
                foreach ($request->prices as $payerId => $priceValue) {
                    if ($priceValue !== null && $priceValue !== '') {
                        PriceList::updateOrCreate(
                            [
                                'study_type_id' => $studyType->id,
                                'payer_id' => $payerId,
                            ],
                            [
                                'price' => (float) $priceValue,
                            ]
                        );
                    }
                }
            }

            // Sincronizar el BOM de insumos del servicio.
            if ($request->has('materials')) {
                $sync = collect($request->materials)
                    ->mapWithKeys(fn ($m) => [(int) $m['material_id'] => ['quantity' => (float) $m['quantity']]]);
                $studyType->materials()->sync($sync);
            }
        });

        return redirect()->back()->with('success', 'Servicio guardado exitosamente.');
    }

    /**
     * Store or update a payer.
     */
    public function storePayer(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:payers,id',
            'name' => 'required|string|max:255',
            'active' => 'required|boolean',
            'category' => 'nullable|in:particular,convenio,aseguradora',
        ]);

        Payer::updateOrCreate(
            ['id' => $request->id],
            [
                'name' => $request->name,
                'active' => $request->active,
                'category' => $request->category ?? 'convenio',
            ]
        );

        return redirect()->back()->with('success', 'Dependencia guardada exitosamente.');
    }

    /**
     * Store a new user or update an existing one.
     */
    public function storeUser(Request $request)
    {
        // Defensa en profundidad: la ruta ya exige can:es-admin, pero gestionar usuarios
        // (rol incluido) es exclusivo del admin aunque alguien registre otra ruta.
        abort_unless(Auth::user()->can('es-admin'), 403);

        $request->validate([
            'id' => 'nullable|exists:users,id',
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $request->id,
            'password' => $request->id ? 'nullable|string|min:6' : 'required|string|min:6',
            'role' => ['required', \Illuminate\Validation\Rule::enum(\App\Enums\UserRole::class)],
            'branch_id' => 'nullable|exists:branches,id',
            'show_kpis' => 'required|boolean',
            'active' => 'required|boolean',
            // Cédula profesional y firma digitalizada del médico (se estampan en el PDF de resultados)
            'professional_id' => 'nullable|string|max:50',
            'signature' => 'nullable|image|mimes:png,jpg,jpeg|max:2048',
        ]);

        DB::transaction(function () use ($request) {
            $data = [
                'name' => $request->name,
                'email' => $request->email,
                'role' => $request->role,
                'branch_id' => $request->branch_id,
                'show_kpis' => $request->show_kpis,
                'active' => $request->active,
                'professional_id' => $request->professional_id,
            ];

            // Imagen de la firma autógrafa (disco 'public')
            if ($request->hasFile('signature')) {
                $data['signature_path'] = $request->file('signature')->store('signatures', 'public');
            }

            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->password);
            }

            if (!$request->id) {
                // Generate a unique 4-digit PIN for new user
                do {
                    $pin = str_pad(rand(0, 9999), 4, '0', STR_PAD_LEFT);
                } while (User::where('pin', $pin)->exists());
                $data['pin'] = $pin;
            }

            User::updateOrCreate(
                ['id' => $request->id],
                $data
            );
        });

        return redirect()->back()->with('success', 'Usuario guardado exitosamente.');
    }

    /**
     * Update a user's PIN code.
     */
    public function updatePin(Request $request, $id)
    {
        // Defensa en profundidad (ver storeUser): el PIN identifica al cobrador en POS;
        // re-asignarlo permite suplantar cobros. Solo admin.
        abort_unless(Auth::user()->can('es-admin'), 403);

        $request->validate([
            'pin' => 'required|string|size:4',
        ]);

        $pin = $request->pin;

        // Ensure PIN uniqueness
        $exists = User::where('pin', $pin)->where('id', '!=', $id)->exists();
        if ($exists) {
            return redirect()->back()->withErrors(['pin' => 'Este PIN ya está asignado a otro usuario.']);
        }

        $user = User::findOrFail($id);
        $user->update(['pin' => $pin]);

        return redirect()->back()->with('success', 'PIN actualizado correctamente.');
    }

    /**
     * Store or update an equipment/room (agenda resource).
     */
    public function storeEquipment(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:equipment,id',
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
            'modality_id' => 'nullable|exists:modalities,id',
            'branch_id' => 'required|exists:branches,id',
            'capacity' => 'nullable|integer|min:1',
            'active' => 'required|boolean',
        ]);

        Equipment::updateOrCreate(
            ['id' => $request->id],
            [
                'name' => $request->name,
                'code' => $request->code,
                'modality_id' => $request->modality_id,
                'branch_id' => $request->branch_id,
                'capacity' => $request->capacity ?? 1,
                'active' => $request->active,
            ]
        );

        return redirect()->back()->with('success', 'Equipo / sala guardado exitosamente.');
    }

    /**
     * Store or update a branch ("Unidad": sucursal física o departamento interno).
     */
    public function storeBranch(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:branches,id',
            'name' => 'required|string|max:255',
            'address' => 'nullable|string|max:255',
        ]);

        Branch::updateOrCreate(
            ['id' => $request->id],
            [
                'name' => $request->name,
                'address' => $request->address,
            ]
        );

        return redirect()->back()->with('success', 'Unidad guardada exitosamente.');
    }

    /**
     * Elimina una unidad. Bloqueado por la BD (restrictOnDelete) si tiene estudios, pagos,
     * equipos u otros registros asociados — se traduce a un mensaje legible en vez de un 500.
     */
    public function destroyBranch(Branch $branch)
    {
        try {
            $branch->delete();
        } catch (\Illuminate\Database\QueryException $e) {
            return redirect()->back()->with('error', 'No se puede eliminar la unidad "'.$branch->name.'": tiene estudios, pagos, equipos u otros registros asociados.');
        }

        return redirect()->back()->with('success', 'Unidad eliminada exitosamente.');
    }

    /**
     * Alta/edición de un quirófano (recurso de la AgendaQX). Gateado por feature.quirofano.
     */
    public function storeOperatingRoom(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:operating_rooms,id',
            'branch_id' => 'required|exists:branches,id',
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
            'color' => 'nullable|string|max:9',
            'sort_order' => 'nullable|integer|min:0',
            'active' => 'required|boolean',
            'notes' => 'nullable|string|max:255',
        ]);

        OperatingRoom::updateOrCreate(
            ['id' => $request->id],
            [
                'branch_id' => $request->branch_id,
                'name' => $request->name,
                'code' => $request->code,
                'color' => $request->color,
                'sort_order' => $request->sort_order ?? 0,
                'active' => $request->active,
                'notes' => $request->notes,
            ]
        );

        return redirect()->back()->with('success', 'Quirófano guardado exitosamente.');
    }

    /**
     * Alta/edición de personal quirúrgico. UI/endpoint compartidos, pero a TABLAS SEPARADAS
     * según $type (cirujanos / anestesiólogos / enfermeras). Gateado por feature.quirofano.
     */
    public function storeStaff(Request $request)
    {
        $models = [
            'surgeon' => Surgeon::class,
            'anesthesiologist' => Anesthesiologist::class,
            'nurse' => Nurse::class,
        ];

        $data = $request->validate([
            'type' => ['required', 'in:surgeon,anesthesiologist,nurse'],
            'id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'professional_id' => ['nullable', 'string', 'max:50'],
            'specialty' => ['nullable', 'string', 'max:120'],
            'branch_id' => ['nullable', 'exists:branches,id'],
            'user_id' => ['nullable', 'exists:users,id'],
            'active' => ['required', 'boolean'],
            // Firma autógrafa en PNG (idealmente con fondo transparente) para empalmar en impresos.
            'signature' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:2048'],
        ]);

        $model = $models[$data['type']];

        $attrs = [
            'name' => $data['name'],
            'professional_id' => $data['professional_id'] ?? null,
            'specialty' => $data['specialty'] ?? null,
            'branch_id' => $data['branch_id'] ?? null,
            'user_id' => $data['user_id'] ?? null,
            'active' => $data['active'],
        ];

        // Firma: se guarda en uploads_disk (GCS privado en la nube). Se estampa en los impresos.
        if ($request->hasFile('signature')) {
            $attrs['signature_path'] = $request->file('signature')->store('signatures', config('filesystems.uploads_disk'));
        }

        $model::updateOrCreate(['id' => $data['id'] ?? null], $attrs);

        $labels = ['surgeon' => 'Cirujano', 'anesthesiologist' => 'Anestesiólogo', 'nurse' => 'Enfermera/o'];

        return redirect()->back()->with('success', $labels[$data['type']].' guardado exitosamente.');
    }

    /** Alta/edición de médico tratante (catálogo Doctor) con firma autógrafa opcional. */
    public function storeDoctor(Request $request)
    {
        $data = $request->validate([
            'id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'professional_id' => ['nullable', 'string', 'max:50'],
            'specialty' => ['nullable', 'string', 'max:120'],
            'active' => ['required', 'boolean'],
            'signature' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:2048'],
        ]);

        $attrs = [
            'name' => $data['name'],
            'professional_id' => $data['professional_id'] ?? null,
            'specialty' => $data['specialty'] ?? null,
            'active' => $data['active'],
        ];
        if ($request->hasFile('signature')) {
            $attrs['signature_path'] = $request->file('signature')->store('signatures', config('filesystems.uploads_disk'));
        }

        \App\Models\Doctor::updateOrCreate(['id' => $data['id'] ?? null], $attrs);

        return redirect()->back()->with('success', 'Médico tratante guardado exitosamente.');
    }

    /** Sirve la firma autógrafa del médico tratante (preview en el catálogo). */
    public function doctorSignature(int $id)
    {
        $doctor = \App\Models\Doctor::findOrFail($id);
        abort_unless($doctor->signature_path, 404);
        $disk = \Illuminate\Support\Facades\Storage::disk(config('filesystems.uploads_disk'));
        abort_unless($disk->exists($doctor->signature_path), 404);

        return response($disk->get($doctor->signature_path), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** Sirve la imagen de la firma autógrafa del personal (preview en el catálogo). */
    public function staffSignature(string $type, int $id)
    {
        $models = ['surgeon' => Surgeon::class, 'anesthesiologist' => Anesthesiologist::class, 'nurse' => Nurse::class];
        abort_unless(isset($models[$type]), 404);
        $staff = $models[$type]::findOrFail($id);
        abort_unless($staff->signature_path, 404);

        $disk = \Illuminate\Support\Facades\Storage::disk(config('filesystems.uploads_disk'));
        abort_unless($disk->exists($staff->signature_path), 404);

        return response($disk->get($staff->signature_path), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }
}
