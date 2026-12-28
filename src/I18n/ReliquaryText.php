<?php

declare(strict_types=1);

namespace VonNeumannGame\I18n;

final class ReliquaryText
{
    public const CARRIER = 'You have recovered our Ancestral Reliquary. Would you bring it to our sister planet so we can restore contact? We must warn you that this artifact seems to attract the Others.';
    private const CARRIER_FR = 'Vous venez de recueillir le Reliquaire de nos ancêtres. Pourriez-vous le porter à notre planète sœur pour nous aider à renouer le contact ? Nous devons vous avertir que cet artéfact semble attirer les Others.';

    public const OFFER = <<<'TEXT'
To you who travel among the stars,

Long ago, our ancestors left their homeworld. At the end of their journey, they parted ways and settled on two planets in separate star systems.

For centuries, our civilization has suffered from an affliction whose nature we do not understand. Generation after generation, our knowledge fades away. Our cities have fallen, our machines have fallen silent, and our people have returned to an age of belief and superstition.

Only a handful of us remain to preserve the knowledge of our ancestors. We carry on our work in the utmost secrecy, hidden from a society that no longer understands the technologies it has inherited.

We possess an artifact that our ancestors brought with them during their exodus. We hope it will allow the inhabitants of our sister planet to restore communications between our two worlds. Yet we do not know what has become of them since our last contact.

Our resources are meager. We can still place this object in orbit, but we lost the ability to travel among the stars long ago.

That is why we ask for your help.

We must warn you, however: this artifact seems to draw the attention of those you may know as the Others. We do not understand why.

Would you be willing to carry it to our sister planet? We will transmit its coordinates to you.

You may be our last hope of reaching them again.
TEXT;

    private const OFFER_FR = <<<'TEXT'
À vous qui voyagez entre les étoiles,

Il y a bien longtemps, nos ancêtres quittèrent leur monde d'origine. Au terme de leur voyage, ils se séparèrent et s'établirent sur deux planètes, dans deux systèmes stellaires distincts.

Depuis plusieurs siècles, notre civilisation est victime d'un mal dont nous ignorons la nature. Génération après génération, nos connaissances disparaissent. Nos cités se sont effondrées, nos machines se sont tues et notre peuple est revenu à un âge de croyances et de superstitions.

Nous ne sommes plus qu'une poignée à préserver les connaissances de nos ancêtres. Nous poursuivons nos travaux dans le plus grand secret, à l'abri d'une société qui ne comprend plus les technologies dont elle a pourtant hérité.

Nous avons en notre possession un artéfact que nos ancêtres ont emporté lors de leur exode. Nous espérons qu'il permettra aux habitants de notre planète sœur de rétablir les communications entre nos deux mondes. Nous ignorons cependant ce qu'il est advenu d'eux depuis notre dernier contact.

Nos moyens sont dérisoires. Nous sommes encore capables de placer cet objet en orbite, mais nous avons depuis longtemps perdu la capacité de voyager entre les étoiles.

C'est pourquoi nous sollicitons votre aide.

Nous devons néanmoins vous avertir : cet artéfact semble attirer l'attention de ceux que vous connaissez peut-être sous le nom d'Others. Nous n'en comprenons pas la raison.

Accepteriez-vous de le transporter jusqu'à notre planète sœur ? Nous vous transmettrons ses coordonnées.

Vous représentez peut-être notre dernière chance de renouer avec elle.
TEXT;

    public const ALERT = 'A new object has just been placed in orbit around %s. A Manny can recover the Ancestral Reliquary.';
    private const ALERT_FR = 'Un nouvel objet vient d’être placé en orbite autour de la planète %s. Le Reliquaire ancestral peut être récupéré à l’aide d’une manny.';

    public const ACCEPTED = <<<'TEXT'
Thank you for agreeing to help us.

We have just launched our last rocket. The artifact is now in orbit around our planet.

Our sister planet is in sector %s.

We do not know what you will find there. We can only hope someone remains to welcome you.

Safe travels, messenger of the stars.
TEXT;

    private const ACCEPTED_FR = <<<'TEXT'
Merci d’avoir accepté de nous aider.

Nous venons de procéder au lancement de notre dernière fusée. L’artéfact est désormais en orbite autour de notre planète.

Notre planète sœur se trouve dans le secteur %s.

Nous ignorons ce que vous y trouverez. Nous espérons seulement qu’il reste quelqu’un pour vous accueillir.

Bon voyage, messager des étoiles.
TEXT;

    public const VISITOR = <<<'TEXT'
To you who travel among the stars,

Long ago, our ancestors parted ways to settle on two separate worlds. We lost contact with our sister planet centuries ago.

We entrusted %s with the task of delivering an artifact passed down by our ancestors. We hope it will allow our two peoples to communicate again.

But we fear we may have asked too much.

The artifact seems to draw the attention of those you may know as the Others.

We do not know how the journey is going, and we have no means of offering assistance.

If your paths should cross, perhaps you could lend a hand?

You would have the gratitude of our entire people. At least, of the handful of us who still know that other worlds exist.
TEXT;

    private const VISITOR_FR = <<<'TEXT'
À vous qui voyagez entre les étoiles,

Il y a bien longtemps, nos ancêtres se séparèrent pour s’établir sur deux mondes distincts. Depuis plusieurs siècles, nous avons perdu tout contact avec notre planète sœur.

Nous avons confié à %s la tâche de lui remettre un artéfact hérité de nos ancêtres. Nous espérons qu’il permettra à nos deux peuples de communiquer à nouveau.

Mais nous craignons de lui avoir confié un fardeau plus lourd que nous ne l’imaginions.

Cet artéfact semble attirer l’attention de ceux que vous connaissez peut-être sous le nom d’Others.

Nous ignorons où en est son voyage, et nos moyens ne nous permettent pas de lui porter assistance.

Si vos chemins venaient à se croiser, peut-être pourriez-vous lui offrir votre aide ?

Vous auriez alors la gratitude de tout un peuple. Du moins, de la poignée d’entre nous qui sait encore qu’il existe d’autres mondes.
TEXT;

    public static function answers(string $language): array
    {
        $labels = $language === 'fr' ? ['Oui', 'Non', 'Plus tard'] : ['Yes', 'No', 'Later'];
        return array_map(static fn(string $value, string $label) => compact('value', 'label'), ['accept', 'decline', 'later'], $labels);
    }

    /** Localize only the planet's own messages. Decisions always use the source form ID and stable value. */
    public static function french(string $body): string
    {
        if ($body === self::CARRIER) { return self::CARRIER_FR; }
        if ($body === self::OFFER) { return self::OFFER_FR; }
        foreach ([self::ALERT => self::ALERT_FR, self::ACCEPTED => self::ACCEPTED_FR, self::VISITOR => self::VISITOR_FR] as $template => $translation) {
            [$before, $after] = explode('%s', $template);
            if (str_starts_with($body, $before) && str_ends_with($body, $after)) {
                return sprintf($translation, substr($body, strlen($before), -strlen($after)));
            }
        }
        return $body;
    }
}
