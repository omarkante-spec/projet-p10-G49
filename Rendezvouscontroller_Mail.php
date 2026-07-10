<?php

// Gestion complète des rendez-vous + notifications

namespace App\Http\Controllers;

use App\Models\Rendezvous;
use App\Models\Doctor;
use App\Mail\RendezvousConfirme;
use App\Mail\RendezvousAnnule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Carbon\Carbon;

class RendezvousController extends Controller
{
    // ── CRÉER UN RENDEZ-VOUS 
    public function store(Request $request)
    {
        $request->validate([
            'doctor_id'  => 'required|exists:doctors,id',
            'date_heure' => 'required|date|after:now',
            'motif'      => 'required|string|max:500',
        ]);

        // 1. Vérifier que le créneau est disponible
        $conflit = Rendezvous::where('doctor_id', $request->doctor_id)
            ->where('date_heure', $request->date_heure)
            ->whereIn('statut', ['confirme', 'en_attente'])
            ->exists();

        if ($conflit) {
            return response()->json([
                'success' => false,
                'message' => 'Ce créneau est déjà réservé. Veuillez choisir un autre horaire.'
            ], 409);
        }

        // 2. Créer le RDV
        $rdv = Rendezvous::create([
            'patient_id' => $request->user()->id,
            'doctor_id'  => $request->doctor_id,
            'date_heure' => $request->date_heure,
            'motif'      => $request->motif,
            'statut'     => 'en_attente',
            'duree'      => 30, // minutes
        ]);

        $rdv->load(['patient', 'doctor.user', 'doctor.specialite']);

        // 3. Envoyer email de confirmation au patient
        try {
            Mail::to($rdv->patient->email)
                ->send(new RendezvousConfirme($rdv));
        } catch (\Exception $e) {
            // Log mais ne pas bloquer si l'email échoue
            \Log::warning("Email RDV non envoyé : " . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Rendez-vous créé avec succès',
            'data'    => $rdv
        ], 201);
    }

    // ── LISTE DES RDV (selon rôle) 
    public function index(Request $request)
    {
        $user  = $request->user();
        $query = Rendezvous::with(['patient', 'doctor.user', 'doctor.specialite']);

        if ($user->role === 'patient') {
            $query->where('patient_id', $user->id);
        } elseif ($user->role === 'medecin') {
            $query->where('doctor_id', $user->doctor->id);
        }
        // admin voit tout

        // Filtre par statut
        if ($request->has('statut')) {
            $query->where('statut', $request->statut);
        }

        // Filtre par date
        if ($request->has('date')) {
            $query->whereDate('date_heure', $request->date);
        }

        $rdvs = $query->orderBy('date_heure', 'desc')->paginate(15);

        return response()->json(['success' => true, 'data' => $rdvs]);
    }

    // ── DÉTAIL D'UN RDV 
    public function show(Request $request, $id)
    {
        $rdv  = Rendezvous::with(['patient', 'doctor.user', 'doctor.specialite'])->findOrFail($id);
        $user = $request->user();

        // Vérification d'accès
        $accesAutorise = $user->role === 'admin'
            || $rdv->patient_id === $user->id
            || ($user->doctor && $rdv->doctor_id === $user->doctor->id);

        if (!$accesAutorise) {
            return response()->json(['success' => false, 'message' => 'Accès refusé'], 403);
        }

        return response()->json(['success' => true, 'data' => $rdv]);
    }

    // ── CONFIRMER UN RDV (médecin) 
    public function confirmer(Request $request, $id)
    {
        $rdv = Rendezvous::findOrFail($id);

        if ($request->user()->role !== 'medecin' || $request->user()->doctor->id !== $rdv->doctor_id) {
            return response()->json(['success' => false, 'message' => 'Accès refusé'], 403);
        }

        $rdv->update(['statut' => 'confirme']);

        // Notifier le patient
        try {
            Mail::to($rdv->patient->email)->send(new RendezvousConfirme($rdv->fresh()->load('patient','doctor.user')));
        } catch (\Exception $e) {}

        return response()->json(['success' => true, 'message' => 'RDV confirmé', 'data' => $rdv]);
    }

    // ── ANNULER UN RDV 
    public function annuler(Request $request, $id)
    {
        $rdv  = Rendezvous::findOrFail($id);
        $user = $request->user();

        $peutAnnuler = $user->role === 'admin'
            || $rdv->patient_id === $user->id
            || ($user->doctor && $rdv->doctor_id === $user->doctor->id);

        if (!$peutAnnuler) {
            return response()->json(['success' => false, 'message' => 'Accès refusé'], 403);
        }

        // Vérifier délai d'annulation (2h minimum avant)
        if ($rdv->patient_id === $user->id && Carbon::parse($rdv->date_heure)->diffInHours(now()) < 2) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible d\'annuler moins de 2h avant le rendez-vous'
            ], 422);
        }

        $rdv->update(['statut' => 'annule']);

        try {
            Mail::to($rdv->patient->email)->send(new RendezvousAnnule($rdv->fresh()->load('patient','doctor.user')));
        } catch (\Exception $e) {}

        return response()->json(['success' => true, 'message' => 'RDV annulé', 'data' => $rdv]);
    }

    // ── STATISTIQUES (admin) 
    public function statistiques()
    {
        return response()->json([
            'success' => true,
            'data' => [
                'total'           => Rendezvous::count(),
                'en_attente'      => Rendezvous::where('statut', 'en_attente')->count(),
                'confirmes'       => Rendezvous::where('statut', 'confirme')->count(),
                'annules'         => Rendezvous::where('statut', 'annule')->count(),
                'aujourd_hui'     => Rendezvous::whereDate('date_heure', today())->count(),
                'cette_semaine'   => Rendezvous::whereBetween('date_heure', [now()->startOfWeek(), now()->endOfWeek()])->count(),
            ]
        ]);
    }
}

//  — app/Mail/RendezvousConfirme.php
namespace App\Mail;

use App\Models\Rendezvous;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class RendezvousConfirme extends Mailable
{
    use SerializesModels;

    public function __construct(public Rendezvous $rdv) {}

    public function build()
    {
        return $this
            ->subject('✅ Votre rendez-vous est confirmé — Clinique Médicale')
            ->view('emails.rdv_confirme')
            ->with([
                'patient'    => $this->rdv->patient,
                'medecin'    => $this->rdv->doctor->user,
                'specialite' => $this->rdv->doctor->specialite->nom ?? '',
                'date_heure' => \Carbon\Carbon::parse($this->rdv->date_heure)->format('d/m/Y à H:i'),
                'motif'      => $this->rdv->motif,
            ]);
    }
}

//  — resources/views/emails/rdv_confirme.blade.php
/*
<!DOCTYPE html>
<html><body style="font-family:Arial,sans-serif;background:#f5f5f5;padding:20px">
<div style="max-width:600px;margin:auto;background:white;border-radius:10px;overflow:hidden">
  <div style="background:#1a6b3a;padding:30px;text-align:center">
    <h1 style="color:white;margin:0">✅ RDV Confirmé</h1>
  </div>
  <div style="padding:30px">
    <p>Bonjour <strong>{{ $patient->prenom }} {{ $patient->nom }}</strong>,</p>
    <p>Votre rendez-vous a été confirmé.</p>
    <table style="width:100%;border-collapse:collapse;margin:20px 0">
      <tr><td style="padding:10px;background:#f0faf4;font-weight:bold">Médecin</td>
          <td style="padding:10px">Dr. {{ $medecin->prenom }} {{ $medecin->nom }} — {{ $specialite }}</td></tr>
      <tr><td style="padding:10px;background:#f0faf4;font-weight:bold">Date & Heure</td>
          <td style="padding:10px">{{ $date_heure }}</td></tr>
      <tr><td style="padding:10px;background:#f0faf4;font-weight:bold">Motif</td>
          <td style="padding:10px">{{ $motif }}</td></tr>
    </table>
    <p>Merci de vous présenter dans 10 minutes avant l'heure.</p>
  </div>
</div>
</body></html>
*/

//  — app/Models/Rendezvous.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Rendezvous extends Model
{
    protected $table    = 'rendezvous';
    protected $fillable = ['patient_id', 'doctor_id', 'date_heure', 'duree', 'motif', 'statut', 'notes'];
    protected $casts    = ['date_heure' => 'datetime'];

    public function patient() { return $this->belongsTo(User::class, 'patient_id'); }
    public function doctor()  { return $this->belongsTo(Doctor::class, 'doctor_id'); }

    public function getStatutLabelAttribute()
    {
        return match($this->statut) {
            'en_attente' => '⏳ En attente',
            'confirme'   => '✅ Confirmé',
            'annule'     => '❌ Annulé',
            'termine'    => '✔️ Terminé',
            default      => $this->statut
        };
    }
}
