<?php

namespace App\Services\Just;

/**
 * Portal Just n-a răspuns deloc: legătura nu s-a făcut ori a expirat.
 *
 * Se deosebește de un refuz al serviciului, fiindcă aici n-are rost să mai
 * întrebi o dată imediat: următoarea cerere ar aștepta la fel de mult.
 */
class PortalJustFaraRaspunsException extends PortalJustException
{
}
