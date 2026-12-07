<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class ClozePilotRace
{
    public static function run(Closure $request): array
    {
        DB::disconnect();
        $workers = [self::spawn($request), self::spawn($request)];
        foreach ($workers as [$socket]) {
            fwrite($socket, "go\n");
        }
        $results = [];
        foreach ($workers as [$socket, $pid]) {
            $results[] = trim((string) fgets($socket));
            fclose($socket);
            pcntl_waitpid($pid, $status);
        }
        DB::purge();

        return $results;
    }

    private static function spawn(Closure $request): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('Cannot create worker sockets.');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Cannot fork a request worker.');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            self::worker($pair[1], $request);
        }
        fclose($pair[1]);
        stream_set_timeout($pair[0], 15);

        return [$pair[0], $pid];
    }

    private static function worker($socket, Closure $request): never
    {
        DB::purge();
        stream_set_timeout($socket, 15);
        fgets($socket);
        try {
            DB::statement("SET statement_timeout = '10s'");
            fwrite($socket, $request()."\n");
        } catch (Throwable $failure) {
            fwrite($socket, 'ERROR: '.$failure->getMessage()."\n");
        }
        fclose($socket);
        DB::disconnect();
        exit(0);
    }
}
