<?php

namespace NativePdf\Exceptions;

/** No render slot became free within native-pdf.concurrency.wait_timeout. */
class ConcurrencyLimitException extends NativePdfException {}
