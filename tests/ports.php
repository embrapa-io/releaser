<?php
/**
 * Testes das partes puras da leitura das portas de um docker-compose.yaml pelo 'io install':
 * DockerCompose::publishedPorts (o que o compose publica no servidor, lido do texto sem interpolar) e
 * DockerCompose::fixedPorts (as portas do servidor escritas no arquivo, sem variável: o proxy reverso).
 * O 'io install' de ponta a ponta está em tests/install-integration.sh.
 *
 * Uso: php tests/ports.php — sai com código 1 se algum caso falhar. Precisa da extensão yaml (a imagem do Releaser tem).
 */

error_reporting (E_ALL);

$root = __DIR__ . DIRECTORY_SEPARATOR .'..'. DIRECTORY_SEPARATOR;

require_once $root .'plugin'. DIRECTORY_SEPARATOR .'Orchestrator.php';
require_once $root .'plugin'. DIRECTORY_SEPARATOR .'DockerCompose.php';

$failures = 0;
$total = 0;

function check ($label, $condition, $detail = '')
{
	global $failures, $total;

	$total++;

	if ($condition) { echo "ok   ". $label ."\n"; return; }

	$failures++;

	echo "FAIL ". $label . ($detail !== '' ? "\n     ". $detail : '') ."\n";
}

// 'serviço: porta do servidor>porta do contêiner[/udp]', para comparar numa linha
function flat ($ports)
{
	if ($ports === NULL) return NULL;

	return array_map (function ($p) { return $p ['service'] .': '. ($p ['variable'] ? '$' : '') . $p ['published'] .'>'. $p ['target'] . ($p ['protocol'] !== 'tcp' ? '/'. $p ['protocol'] : ''); }, $ports);
}

function same ($label, $got, $expected)
{
	check ($label, $got === $expected, 'esperado: '. json_encode ($expected) .' | obtido: '. json_encode ($got));
}

// Os dois boilerplates de proxy reverso: a 80 e a 443 escritas no arquivo

$npm = <<<'YAML'
services:
  proxy:
    image: jc21/nginx-proxy-manager:2
    ports:
      - 80:80
      - 443:443
      - ${ADMIN_PORT}:81
    networks:
      - stack
  db:
    image: jc21/mariadb-aria:10.11.5
  backup:
    image: jc21/mariadb-aria:10.11.5
    profiles:
      - cli
networks:
  stack:
    external: true
YAML;

$caddy = <<<'YAML'
services:
  caddy:
    build:
      context: .
    ports:
      - 80:80
      - 443:443
      # HTTP/3 (QUIC)
      - 443:443/udp
  backup:
    build:
      context: .
    profiles:
      - cli
YAML;

same ('nginx-proxy-manager: 80 e 443 escritas, painel por variável', flat (DockerCompose::publishedPorts ($npm)), [ 'proxy: 80>80', 'proxy: 443>443', 'proxy: $ADMIN_PORT>81' ]);
same ('nginx-proxy-manager: portas escritas = 80 e 443', DockerCompose::fixedPorts ($npm, 'release'), [ 80, 443 ]);
same ('caddy: o protocolo é lido', flat (DockerCompose::publishedPorts ($caddy)), [ 'caddy: 80>80', 'caddy: 443>443', 'caddy: 443>443/udp' ]);
same ('caddy: portas escritas = 80 e 443 (a 443/udp não repete)', DockerCompose::fixedPorts ($caddy, 'release'), [ 80, 443 ]);

// App comum e proxy antigo, com tudo em variáveis PORT: nenhuma porta escrita

$app = "services:\n  web:\n    image: nginx\n    ports:\n      - \${PORT}:80\n  pgadmin:\n    image: dpage/pgadmin4\n    ports:\n      - \${PGADMIN_PORT}:80\n";

same ('app comum (${PORT}:80): nenhuma porta escrita', DockerCompose::fixedPorts ($app, 'release'), []);

$old = "services:\n  proxy:\n    image: x\n    ports:\n      - \${HTTP_PORT}:80\n      - \${HTTPS_PORT}:443\n      - \${ADMIN_PORT}:81\n";

same ('proxy com as portas em variáveis (fork antigo do NPM): nenhuma porta escrita', DockerCompose::fixedPorts ($old, 'release'), []);
same ('proxy com as portas em variáveis: as três, por variável', flat (DockerCompose::publishedPorts ($old)), [ 'proxy: $HTTP_PORT>80', 'proxy: $HTTPS_PORT>443', 'proxy: $ADMIN_PORT>81' ]);

// Sintaxes

$forms = <<<'YAML'
services:
  a:
    image: x
    ports:
      - "$HTTP:80"
      - "${HTTPS:-8443}:443"
      - "127.0.0.1:${ADMIN}:81"
      - "[::1]:${V6}:82"
      - "127.0.0.1:8081:83"
      - target: 9000
        published: ${LONG}
        protocol: UDP
      - target: 9001
        published: "9001"
      - 8022:22
      - 22:22
      - "3000"
      - 4000
      - "8000-8010:8000-8010"
      - "${RANGE}-9:90"
      - ${BAD-NAME-}:91
YAML;

same ('sintaxes: $VAR, ${VAR:-padrão}, IP na frente, forma longa, base 60 do YAML, só a do contêiner e faixas', flat (DockerCompose::publishedPorts ($forms)), [
	'a: $HTTP>80', 'a: $HTTPS>443', 'a: $ADMIN>81', 'a: $V6>82', 'a: 8081>83', 'a: $LONG>9000/udp', 'a: 9001>9001', 'a: 8022>22', 'a: 22>22', 'a: $BAD>91'
]);

same ('sintaxes: portas escritas em ordem numérica', DockerCompose::fixedPorts ($forms, 'release'), [ 22, 8022, 8081, 9001 ]);

$long = "services:\n  a:\n    image: x\n    ports:\n      - { target: 80, published: 80 }\n      - { target: 443, published: \"443\", protocol: tcp }\n      - { target: 81, published: \"\${ADMIN}\" }\n      - { target: 82 }\n";

same ('forma longa: publicadas com número são escritas; por variável ou sem a do servidor, não', DockerCompose::fixedPorts ($long, 'release'), [ 80, 443 ]);

// Perfis: só conta o serviço que sobe no estágio

$profiles = <<<'YAML'
services:
  proxy:
    image: x
    ports: [ "80:80", "443:443" ]
    profiles: [ release ]
  mail:
    image: x
    ports: [ "8025:8025" ]
    profiles: [ development, alpha ]
  job:
    image: x
    ports: [ "9999:9999" ]
    profiles: [ cli ]
  always:
    image: x
    ports: [ "7000:7000" ]
YAML;

same ('perfis em release: o proxy e o serviço sem perfil', DockerCompose::fixedPorts ($profiles, 'release'), [ 80, 443, 7000 ]);
same ('perfis em alpha: o proxy fica de fora, o de alpha entra', DockerCompose::fixedPorts ($profiles, 'alpha'), [ 7000, 8025 ]);
same ('sem estágio: todos os serviços', DockerCompose::fixedPorts ($profiles), [ 80, 443, 7000, 8025, 9999 ]);

// Âncoras e merge do YAML

$anchors = "x-ports: &ports\n  ports:\n    - 80:80\n    - 443:443\nservices:\n  a:\n    image: x\n    <<: *ports\n";

same ('portas herdadas por âncora (<<)', DockerCompose::fixedPorts ($anchors, 'release'), [ 80, 443 ]);

// Texto que não é um compose

same ('texto vazio: NULL', DockerCompose::fixedPorts (''), NULL);
same ('YAML inválido: NULL', DockerCompose::fixedPorts ("services:\n  a: [ x\n   b: }\n"), NULL);
same ('YAML sem services: NULL', DockerCompose::fixedPorts ("version: '3'\n"), NULL);
same ('services que não é mapa: NULL', DockerCompose::fixedPorts ("services: nada\n"), NULL);
same ('compose sem portas: lista vazia', DockerCompose::fixedPorts ("services:\n  a:\n    image: x\n"), []);
same ('ports que não é lista: ignorado', DockerCompose::fixedPorts ("services:\n  a:\n    image: x\n    ports: nada\n  b: texto\n"), []);

echo "\n". ($total - $failures) .'/'. $total ." ok\n";

exit ($failures ? 1 : 0);
