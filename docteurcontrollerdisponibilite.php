<?php
namespace App\Http\Controllers;

use App\Models\Doctor;
use App\Models\Specialite;
use App\Models\Disponibilite;
use Illuminate\Http\Request;

class DoctorController extends Controller
{
    // ── LISTE DES MÉDECINS (avec filtres) 
    public function index(Request $request)
    {
        $query = Doctor::with(['user', 'specialite', 'disponibilites'])
            ->whereHas('user', fn($q) => $q->where('statut', 'actif'));

        // Filtre par spécialité
        if ($request->has('specialite_id')) {
            $query->where('specialite_id', $request->specialite_id);
        }

        // Filtre par nom
        if ($request->has('search')) {
            $query->whereHas('user', function ($q) use ($request) {
                $q->where('nom', 'like', "%{$request->search}%")
                  ->orWhere('prenom', 'like', "%{$request->search}%");
            });
        }

        // Filtre par tarif max
        if ($request->has('tarif_max')) {
            $query->where('tarif', '<=', $request->tarif_max);
        }

        $doctors = $query->paginate(12);

        return response()->json(['success' => true, 'data' => $doctors]);
    }

    // ── DÉTAIL D'UN MÉDECIN 
    public function show($id)
    {
        $doctor = Doctor::with([
            'user',
            'specialite',
            'disponibilites' => fn($q) => $q->where('actif', true)->orderBy('jour_semaine')
        ])->findOrFail($id);

        return response()->json(['success' => true, 'data' => $doctor]);
    }

    // ── CRÉER PROFIL MÉDECIN 
    public function store(Request $request)
    {
        $request->validate([
            'user_id'       => 'required|exists:users,id',
            'specialite_id' => 'required|exists:specialites,id',
            'numero_ordre'  => 'required|string|unique:doctors,numero_ordre',
            'etablissement' => 'required|string|max:200',
            'tarif'         => 'required|numeric|min:0',
            'bio'           => 'nullable|string|max:1000',
        ]);

        $doctor = Doctor::create($request->only([
            'user_id', 'specialite_id', 'numero_ordre',
            'etablissement', 'tarif', 'bio'
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Profil médecin créé',
            'data'    => $doctor->load(['user', 'specialite'])
        ], 201);
    }

    // ── METTRE À JOUR PROFIL MÉDECIN 
    public function update(Request $request, $id)
    {
        $doctor = Doctor::findOrFail($id);

        // Seul le médecin lui-même ou un admin peut modifier
        if ($request->user()->id !== $doctor->user_id && $request->user()->role !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Accès refusé'], 403);
        }

        $doctor->update($request->only(['etablissement', 'tarif', 'bio', 'specialite_id']));

        return response()->json([
            'success' => true,
            'message' => 'Profil mis à jour',
            'data'    => $doctor->fresh()->load(['user', 'specialite'])
        ]);
    }

    // ── CRÉNEAUX DISPONIBLES D'UN MÉDECIN POUR UNE DATE ─────
    public function creneauxDisponibles(Request $request, $id)
    {
        $request->validate(['date' => 'required|date|after_or_equal:today']);

        $doctor = Doctor::findOrFail($id);
        $date   = \Carbon\Carbon::parse($request->date);
        $jour   = $date->dayOfWeek; // 0=Dim, 1=Lun ...

        // Disponibilités du jour
        $dispo = Disponibilite::where('doctor_id', $id)
            ->where('jour_semaine', $jour)
            ->where('actif', true)
            ->first();

        if (!$dispo) {
            return response()->json(['success' => true, 'creneaux' => []]);
        }

        // RDV déjà pris ce jour-là
        $rdvPris = \App\Models\Rendezvous::where('doctor_id', $id)
            ->whereDate('date_heure', $date)
            ->whereIn('statut', ['confirme', 'en_attente'])
            ->pluck('date_heure')
            ->map(fn($d) => \Carbon\Carbon::parse($d)->format('H:i'))
            ->toArray();

        // Générer les créneaux de 30 min
        $creneaux = [];
        $current  = \Carbon\Carbon::parse($dispo->heure_debut);
        $fin      = \Carbon\Carbon::parse($dispo->heure_fin);

        while ($current < $fin) {
            $heure = $current->format('H:i');
            $creneaux[] = [
                'heure'      => $heure,
                'disponible' => !in_array($heure, $rdvPris),
            ];
            $current->addMinutes(30);
        }

        return response()->json(['success' => true, 'creneaux' => $creneaux]);
    }

    // ── LISTE DES SPÉCIALITÉS 
    public function specialites()
    {
        $specialites = Specialite::withCount('doctors')->orderBy('nom')->get();
        return response()->json(['success' => true, 'data' => $specialites]);
    }
}


 // — DisponibiliteController.php

namespace App\Http\Controllers;

use App\Models\Disponibilite;
use Illuminate\Http\Request;

class DisponibiliteController extends Controller
{
    // Voir ses disponibilités (médecin connecté)
    public function index(Request $request)
    {
        $doctor = $request->user()->doctor;
        if (!$doctor) {
            return response()->json(['success' => false, 'message' => 'Profil médecin introuvable'], 404);
        }

        $dispos = Disponibilite::where('doctor_id', $doctor->id)
            ->orderBy('jour_semaine')
            ->get();

        return response()->json(['success' => true, 'data' => $dispos]);
    }

    // Définir / mettre à jour les disponibilités
    public function upsert(Request $request)
    {
        $request->validate([
            'disponibilites'                 => 'required|array',
            'disponibilites.*.jour_semaine'  => 'required|integer|between:0,6',
            'disponibilites.*.heure_debut'   => 'required|date_format:H:i',
            'disponibilites.*.heure_fin'     => 'required|date_format:H:i|after:disponibilites.*.heure_debut',
            'disponibilites.*.actif'         => 'boolean',
        ]);

        $doctor = $request->user()->doctor;

        foreach ($request->disponibilites as $dispo) {
            Disponibilite::updateOrCreate(
                ['doctor_id' => $doctor->id, 'jour_semaine' => $dispo['jour_semaine']],
                [
                    'heure_debut' => $dispo['heure_debut'],
                    'heure_fin'   => $dispo['heure_fin'],
                    'actif'       => $dispo['actif'] ?? true,
                ]
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Disponibilités mises à jour',
            'data'    => Disponibilite::where('doctor_id', $doctor->id)->get()
        ]);
    }
}


// — app/Models/Doctor.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Doctor extends Model
{
    protected $fillable = [
        'user_id', 'specialite_id', 'numero_ordre',
        'etablissement', 'tarif', 'bio'
    ];

    public function user()        { return $this->belongsTo(User::class); }
    public function specialite()  { return $this->belongsTo(Specialite::class); }
    public function disponibilites() { return $this->hasMany(Disponibilite::class); }
    public function rendezvous()  { return $this->hasMany(Rendezvous::class); }
}

// — app/Models/Disponibilite.php

class Disponibilite extends \Illuminate\Database\Eloquent\Model
{
    protected $fillable = ['doctor_id', 'jour_semaine', 'heure_debut', 'heure_fin', 'actif'];
    protected $casts    = ['actif' => 'boolean'];

    public function doctor() { return $this->belongsTo(Doctor::class); }

    // Noms des jours en français
    public function getNomJourAttribute()
    {
        return ['Dimanche','Lundi','Mardi','Mercredi','Jeudi','Vendredi','Samedi'][$this->jour_semaine];
    }
}
