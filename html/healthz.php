<?php
// Lightweight liveness/readiness probe for Kubernetes.
// Does not touch the database so that a DB blip does not kill the pod; use a
// separate readiness check if you want DB-aware gating.
http_response_code(200);
header('Content-Type: text/plain');
echo "ok\n";
