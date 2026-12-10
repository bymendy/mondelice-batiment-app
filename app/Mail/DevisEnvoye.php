<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * E-mail au client : son devis (ou son avenant) est disponible (lot 3.7-B1).
 *
 * L'e-mail porte un lien personnel, jamais le PDF en pièce jointe : c'est le
 * téléchargement depuis la page qui prouve la consultation. Il ne contient
 * aucun pixel de suivi.
 */
class DevisEnvoye extends Mailable
{
    /**
     * @param string $sujet
     * @param array<string, mixed> $donnees Textes déjà prêts pour les deux vues (HTML et texte).
     * @param string $expediteur Nom affiché de l'expéditeur : l'entreprise.
     * @param string|null $repondreA Adresse de réponse : celle de l'entreprise, sinon celle de l'auteur du devis.
     */
    public function __construct(
        public readonly string $sujet,
        public readonly array $donnees,
        public readonly string $expediteur,
        public readonly ?string $repondreA = null,
    ) {
    }

    /**
     * @return Envelope
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->expediteur),
            replyTo: $this->repondreA === null ? [] : [new Address($this->repondreA, $this->expediteur)],
            subject: $this->sujet,
        );
    }

    /**
     * @return Content
     */
    public function content(): Content
    {
        return new Content(view: 'emails.devis-envoye', text: 'emails.devis-envoye-texte', with: $this->donnees);
    }
}
