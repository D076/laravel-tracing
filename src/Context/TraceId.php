<?php

namespace D076\Tracing\Context;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

final class TraceId
{
    private const CONTEXT_KEY = 'tracing.trace_id';

    public function get(): string
    {
        // Context — источник истины: Laravel сам сериализует его при dispatch
        // и восстанавливает в воркере, так что джобы/события/чейны автоматически
        // наследуют trace_id родителя. Singleton-кеш использовать нельзя — он бы
        // удерживал значение между джобами в одном воркере.
        $id = Context::get(self::CONTEXT_KEY);

        if (is_string($id) && $id !== '') {
            return $id;
        }

        $id = (string) Str::uuid7();
        Context::add(self::CONTEXT_KEY, $id);

        return $id;
    }

    /**
     * @deprecated TraceId keeps no local cache any more, so there is nothing to
     *             reset; the method is kept for backward compatibility. To start
     *             a new trace, forget the `tracing.trace_id` key in Context.
     */
    public function reset(): void
    {
    }
}
