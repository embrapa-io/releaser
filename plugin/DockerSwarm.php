<?php

/*
Requisito:
apt update && apt install nfs-common -y

1. Cria os volumes:
docker volume create --driver local --opt type=nfs --opt o=nfsvers=4,addr=storage.sede.embrapa.br,rw --opt device=:/mnt/nfs/swarm.sede.embrapa.br/agroapp_portal_alpha_db agroapp_portal_alpha_db

2. Build
env $(cat .env.io) docker-compose up --force-recreate --build --no-start

3. Push images to registry
env $(cat .env.io) docker-compose push

4. Deploy
env $(cat .env && cat .env.io) docker stack deploy -c .embrapa/swarm/deployment.yaml agroapp_portal_alpha

One shot services:

1. Get Services
env $(cat .env.sh) docker-compose config --services

2. Build:
env $(cat .env.sh) docker-compose build --force-rm --no-cache [service]

3. Push images to registry:
env $(cat .env.sh) docker-compose push

4. Execute specific service:
docker stack rm agroapp_portal_alpha_backup && docker stack deploy -c .embrapa/swarm/cli/backup.yaml --prune agroapp_portal_alpha_backup
*/

class DockerSwarm extends Orchestrator
{
    // rótulos que o Swarm grava nos containers (ver Orchestrator::containers)
    const STACK_LABEL = 'com.docker.stack.namespace';
    const SERVICE_LABEL = 'com.docker.swarm.service.name';

    const DOCKER = '/usr/bin/docker';
    const DOCKER_COMPOSE = '/usr/bin/docker-compose';

    // $allow (autorizações da build) ainda não vale no Swarm: a validação daqui não confere os volumes dos serviços.
    static public function validate ($path, $namespace, $allow = [])
    {
        return self::checkDockerSwarmFile ($path, $namespace);
    }

    static public function deploy ($path, $name, $allow = [])
    {
        $valid = self::checkDockerSwarmFile ($path, $name);

        if (!$valid)
            throw new Exception ('Invalid build (docker-compose.yaml) or deploy (.embrapa/swarm/deployment.yaml) files! Please check the configuration (volumes, ports, environment variables, etc.)');

        chdir ($path);

        echo "INFO > Trying to run the backup service before deploying...\n";

        // Resultado do backup para o e-mail do deploy (ver Orchestrator::deploy).
        $backup = NULL;

        try
        {
            self::buildAndRunCliService ('backup', $path, $name);

            $backup = TRUE;
        }
        catch (SkipException $e)
        {
            echo "INFO > ". $e->getMessage () .". Nothing to back up. \n";
        }
        catch (Exception $e)
        {
            $backup = FALSE;

            echo "WARNING > Backup service failed: ". $e->getMessage () ."! \n";
        }

        self::createNetwork ($name);

        echo "INFO > Building application with Docker Compose... \n";

        echo 'COMMAND > '. self::env ('.env.io') .' '. self::DOCKER_COMPOSE .' up --force-recreate --build --no-start'."\n";

        // O 2>&1 fica no docker-compose (e não depois dele): é na saída de erro que o Compose escreve o que fez com cada
        // contêiner e o motivo de uma falha. No daemon, a saída de erro do job é descartada e só a saída padrão vira o e-mail;
        // até a 1.26.11-12 o redirecionamento estava num 'exit $?' no fim da linha, e o e-mail de RELEASE ERROR chegava sem o
        // erro (log.embrapa.io, 08/12/2026).
        passthru (self::env ('.env.io') .' '. self::DOCKER_COMPOSE .' up --force-recreate --build --no-start 2>&1', $return);

        if ($return !== 0)
            throw new Exception ('Error when building containers with Docker Compose');

        unset ($return);
        unset ($output);

        echo "INFO > Pushing images to the registry... \n";

        echo 'COMMAND > '. self::env ('.env.io') .' '. self::DOCKER_COMPOSE .' push '."\n";

        exec (''. self::env ('.env.io') .' '. self::DOCKER_COMPOSE .' push 2>&1', $output, $return);

        if ($return !== 0)
        {
            echo implode ("\n", $output) ."\n";

            throw new Exception ('Error when pushing images with Docker Compose');
        }

        unset ($return);
        unset ($stacks);

        echo "INFO > Checking if stack ". $name ." is running...\n";

        echo 'COMMAND > '. self::DOCKER .' stack list --format "{{.Name}}"'."\n";

        exec (self::DOCKER .' stack list --format "{{.Name}}" 2>&1', $stacks, $return);

        if ($return !== 0)
            throw new Exception ("Unable to check deployed stacks");

        if (in_array ($name, $stacks))
        {
            unset ($return);
            unset ($output);

            echo "INFO > Stopping application with Docker Swarm... \n";

            echo 'COMMAND > '. self::env ('.env', '.env.io') .' '. self::DOCKER .' stack rm '. $name ."\n";

            exec (''. self::env ('.env', '.env.io') .' '. self::DOCKER .' stack rm '. $name .' 2>&1', $output, $return);

            echo implode ("\n", $output) ."\n";

            if ($return !== 0)
                echo "ERROR > Error when stopping stack of containers with Docker Swarm! \n";

            sleep (10);
        }

        unset ($return);
        unset ($output);

        echo "INFO > Deploying application stack as '". $name ."' in cluster with Docker Swarm... \n";

        echo 'COMMAND > '. self::env ('.env', '.env.io') .' '. self::DOCKER .' stack deploy -c .embrapa/swarm/deployment.yaml '. $name ."\n";

        exec (''. self::env ('.env', '.env.io') .' '. self::DOCKER .' stack deploy -c .embrapa/swarm/deployment.yaml '. $name .' 2>&1', $output, $return);

        if ($return !== 0)
        {
            echo implode ("\n", $output) ."\n";

            throw new Exception ('Error when deploying stack of containers with Docker Swarm');
        }

        return $backup;
    }

    // A rede é criada no primeiro deploy; nos seguintes, o 'network create' só imprimia o erro "already exists".
    static private function createNetwork ($name)
    {
        exec (self::DOCKER .' network inspect '. escapeshellarg ($name) .' > /dev/null 2>&1', $trash, $return);

        if ($return === 0)
        {
            echo "INFO > Stack network '". $name ."' already exists. \n";

            return;
        }

        unset ($return);

        echo "INFO > Creating a stack network named '". $name ."' with Docker Swarm... \n";

        echo 'COMMAND > '. self::DOCKER .' network create -d overlay '. $name ."\n";

        exec (self::DOCKER .' network create -d overlay '. $name .' 2>&1', $output, $return);

        if ($return !== 0)
            echo implode ("\n", $output) ."\n";
    }

    static public function checkDockerSwarmFile ($folder, $prefix)
    {
        echo "INFO > Validating Docker Compose and Swarm files... \n";

        chdir ($folder);

        if (!file_exists ('.embrapa/swarm/deployment.yaml'))
        {
            echo "ERROR > Missing '.embrapa/swarm/deployment.yaml' file in the app folder! \n";

            return FALSE;
        }

        echo 'COMMAND > '. self::env ('.env', '.env.io') .' '. self::DOCKER_COMPOSE .' -f .embrapa/swarm/deployment.yaml config --profiles'."\n";

        exec (''. self::env ('.env', '.env.io') .' '. self::DOCKER_COMPOSE .' -f .embrapa/swarm/deployment.yaml config --profiles 2>&1', $profiles, $return);

        if ($return !== 0 || sizeof ($profiles) > 0)
        {
            echo "ERROR > Profiles are not supported by Docker Swarm! Found: ". implode (', ', $profiles) .". Please edit '.embrapa/swarm/deployment.yaml' to fix it. \n";

            return FALSE;
        }

        unset ($return);

        echo 'COMMAND > '. self::env ('.env.io') .' '. self::DOCKER_COMPOSE .' config'."\n";

        $out1 = tempnam ('.embrapa', '_');
        $log1 = tempnam ('.embrapa', '_');

        exec (''. self::env ('.env.io') .' '. self::DOCKER_COMPOSE .' config > '. $out1 .' 2> '. $log1, $trash, $return);

        $output = file_exists ($log1) && is_readable ($log1) ? @file ($log1) : [];

        $warning = FALSE;

        if (sizeof ($output))
        {
            $warning = TRUE;

            echo "--- \n";
            echo implode ('', $output);
            echo "--- \n";
        }

        if ($return !== 0)
        {
            echo "ERROR > File 'docker-compose.yaml' is INVALID! Please check the configuration (volumes, ports, environment variables, etc.). \n";

            return FALSE;
        }

        unset ($return);
        unset ($output);

        echo 'COMMAND > '. self::env ('.env', '.env.io') .' '. self::DOCKER_COMPOSE .' -f .embrapa/swarm/deployment.yaml config'."\n";

        $out2 = tempnam ('.embrapa', '_');
        $log2 = tempnam ('.embrapa', '_');

        exec (''. self::env ('.env', '.env.io') .' '. self::DOCKER_COMPOSE .' -f .embrapa/swarm/deployment.yaml config > '. $out2 .' 2> '. $log2, $trash, $return);

        $output = file_exists ($log2) && is_readable ($log2) ? @file ($log2) : [];

        if (sizeof ($output))
        {
            $warning = TRUE;

            echo "--- \n";
            echo implode ('', $output);
            echo "--- \n";
        }

        if ($return !== 0)
        {
            echo "ERROR > File '.embrapa/swarm/deployment.yaml' is INVALID! Please check the configuration (volumes, ports, environment variables, etc.). \n";

            return FALSE;
        }

        unset ($return);
        unset ($output);

        echo "INFO > Trying to validate declared VOLUMEs and PORTs... \n";

        if (!file_exists ($out1) || !is_readable ($out1))
        {
            echo "ERROR > Unable to load the interpolated 'docker-compose.yaml'! \n";

            return FALSE;
        }

        if (!file_exists ($out2) || !is_readable ($out2))
        {
            echo "ERROR > Unable to load the interpolated '.embrapa/swarm/deployment.yaml'! \n";

            return FALSE;
        }

        $cBuild = yaml_parse_file ($out1);
        $cDeply = yaml_parse_file ($out2);

        if ($cBuild === FALSE || !is_array ($cBuild))
        {
            echo "ERROR > Unable to properly load the interpolated 'docker-compose.yaml'! \n";

            return FALSE;
        }

        if ($cDeply === FALSE || !is_array ($cDeply))
        {
            echo "ERROR > Unable to properly load the interpolated '.embrapa/swarm/deployment.yaml'! \n";

            return FALSE;
        }

        $volumes = [];

        if (array_key_exists ('volumes', $cDeply) && is_array ($cDeply ['volumes']))
        {
            echo "INFO > Validating declared VOLUMEs in '.embrapa/swarm/deployment.yaml'... \n";

            foreach ($cDeply ['volumes'] as $name => $volume)
            {
                if (!array_key_exists ('external', $volume) || !(bool) $volume ['external'])
                {
                    echo "ERROR > Volume '". $name ."' is NOT 'external'! See https://docs.docker.com/compose/compose-file/#external-1 for more info. \n";

                    return FALSE;
                }

                $aux = explode ('_', $volume ['name']);

                array_pop ($aux);

                if (implode ('_', $aux) != $prefix)
                {
                    echo "ERROR > Volume '". $name ."' is pointing to '". $volume ['name'] ."'! All mounted volumes must belong to the application context. \n";

                    return FALSE;
                }

                $volumes [] = $name;
            }

            echo "INFO > All external VOLUMEs declared are valid! \n";
        }

        if (array_key_exists ('volumes', $cBuild) && is_array ($cBuild ['volumes']))
        {
            echo "INFO > Validating declared VOLUMEs in 'docker-compose.yaml'... \n";

            foreach ($cBuild ['volumes'] as $name => $volume)
            {
                if (!array_key_exists ('external', $volume) || !(bool) $volume ['external'])
                {
                    echo "ERROR > Volume '". $name ."' is NOT 'external'! See https://docs.docker.com/compose/compose-file/#external-1 for more info. \n";

                    return FALSE;
                }

                $aux = explode ('_', $volume ['name']);

                array_pop ($aux);

                if (implode ('_', $aux) != $prefix)
                {
                    echo "ERROR > Volume '". $name ."' is pointing to '". $volume ['name'] ."'! All mounted volumes must belong to the application context. \n";

                    return FALSE;
                }

                $volumes [] = $name;
            }

            echo "INFO > All external VOLUMEs declared are valid! \n";
        }

        if (!array_key_exists ('networks', $cBuild) || !is_array ($cBuild ['networks']) || sizeof ($cBuild ['networks']) !== 1 ||
            !array_key_exists ('external', $cBuild ['networks'][array_key_first ($cBuild ['networks'])]) || !(bool) $cBuild ['networks'][array_key_first ($cBuild ['networks'])]['external'] ||
            !array_key_exists ('name', $cBuild ['networks'][array_key_first ($cBuild ['networks'])]) || trim ($cBuild ['networks'][array_key_first ($cBuild ['networks'])]['name']) !== $prefix)
            echo "WARNING > It is recommended to have ONE, and only one, external network for the entire stack in 'docker-compose.yaml' (named '". $prefix ."'). See https://docs.docker.com/compose/networking/ for more info. \n";

        if (!array_key_exists ('networks', $cDeply) || !is_array ($cDeply ['networks']) || sizeof ($cDeply ['networks']) !== 1 ||
            !array_key_exists ('external', $cDeply ['networks'][array_key_first ($cDeply ['networks'])]) || !(bool) $cDeply ['networks'][array_key_first ($cDeply ['networks'])]['external'] ||
            !array_key_exists ('name', $cDeply ['networks'][array_key_first ($cDeply ['networks'])]) || trim ($cDeply ['networks'][array_key_first ($cDeply ['networks'])]['name']) !== $prefix)
            echo "WARNING > It is recommended to have ONE, and only one, external network for the entire stack in '.embrapa/swarm/deployment.yaml' (named '". $prefix ."'). See https://docs.docker.com/compose/networking/ for more info. \n";

        $network = array_key_first ($cDeply ['networks']);

        echo "INFO > External stack network in use is valid! \n";

        if (!array_key_exists ('services', $cBuild) || !is_array ($cBuild ['services']) ||
            !array_key_exists ('services', $cDeply) || !is_array ($cDeply ['services']))
        {
            echo "ERROR > Unable to load the services from the config files! Check 'docker-compose.yaml' and '.embrapa/swarm/deployment.yaml'. \n";

            return FALSE;
        }

        $invalidPorts = [];

        foreach ($cDeply ['services'] as $name => $service)
        {
            if (!array_key_exists ($name, $cBuild ['services']))
            {
                echo "ERROR > Service '". $name ."', present in '.embrapa/swarm/deployment.yaml', is NOT declared in 'docker-compose.yaml'! \n";

                return FALSE;
            }

            if (in_array ($name, self::CLI_SERVICES))
            {
                echo "ERROR > Service '". $name ."', present in '.embrapa/swarm/deployment.yaml', is for CLI only! \n";

                return FALSE;
            }

            if (!isset ($service ['image']) || !isset ($cBuild ['services'][$name]['image']))
            {
                echo "ERROR > Service '". $name ."' has no image! Check 'docker-compose.yaml' and '.embrapa/swarm/deployment.yaml'. \n";

                return FALSE;
            }

            if (trim ($service ['image']) != trim ($cBuild ['services'][$name]['image']))
            {
                echo "ERROR > Image for service '". $name ."' in 'docker-compose.yaml' is NOT equal in '.embrapa/swarm/deployment.yaml'. \n";

                return FALSE;
            }

            if (!isset ($service ['networks']) || !is_array ($service ['networks']) ||
                sizeof ($service ['networks']) !== 1 || !array_key_exists ($network, $service ['networks']))
                echo "WARNING > Service '". $name ."' does not reference the '". $prefix ."' external network (aliased as '". $network ."')! Check '.embrapa/swarm/deployment.yaml'. \n";

            if (isset ($service ['deploy']['mode']) && trim ($service ['deploy']['mode']) != 'global')
            {
                echo "ERROR > Currently, more than one instance per cluster node is not accepted! Remove the deploy mode or change it to 'global' in service '". $name ."' in '.embrapa/swarm/deployment.yaml'. \n";

                return FALSE;
            }

            if (!isset ($service ['deploy']['restart_policy']['condition']) || trim ($service ['deploy']['restart_policy']['condition']) !== 'on-failure')
            {
                echo "ERROR > Change the 'restart_policy' condition of service '". $name ."' in '.embrapa/swarm/deployment.yaml' to 'on-failure'! \n";

                return FALSE;
            }

            if (isset ($service ['deploy']['update_config']) || isset ($service ['deploy']['replicas']) || isset ($service ['deploy']['resources']['reservations']))
            {
                echo "ERROR > Currently, the 'update_config', 'replicas' and 'resources.reservations' attributes are not accepted! Remove them from service '". $name ."' in '.embrapa/swarm/deployment.yaml'. \n";

                return FALSE;
            }

            if (isset ($service ['volumes']))
                foreach ($service ['volumes'] as $trash => $volume)
                    if (!in_array ($volume ['source'], $volumes))
                    {
                        echo "ERROR > Volume named '". $volume ['source'] ."' used by service '". $name ."' is not declared as external in '.embrapa/swarm/deployment.yaml'. \n";

                        return FALSE;
                    }
        }

        if (sizeof ($invalidPorts))
        {
            echo "ERROR > Trying to use PORTs that are not defined in the application configuration: ". implode (", ", $invalidPorts) ."! \n";

            return FALSE;
        }

        echo "INFO > All published PORTs are valid! \n";

        echo 'COMMAND > '. self::env ('.env.sh') .' '. self::DOCKER_COMPOSE .' config --services'."\n";

        exec (''. self::env ('.env.sh') .' '. self::DOCKER_COMPOSE .' config --services 2>/dev/null', $services, $return);

        $cli = self::CLI_SERVICES;

        foreach ($cli as $index => $service)
            if (in_array ($service, $services) && file_exists ('.embrapa/swarm/cli/'. $service .'.yaml'))
                unset ($cli [$index]);

        if (sizeof ($cli))
        {
            echo "WARNING > Some recommended CLI services were NOT FOUND in 'docker-compose.yaml' or '.embrapa/swarm/cli/': ". implode (", ", $cli) ."! Please check the configuration. \n";

            $warning = TRUE;
        }

        if ($warning)
            echo "WARNING > File 'docker-compose.yaml' (for BUILD) and '.embrapa/swarm/deployment.yaml' (for DEPLOY) are VALID, but have some warnings to fix! \n";
        else
            echo "SUCCESS > File 'docker-compose.yaml' (for BUILD) and '.embrapa/swarm/deployment.yaml' (for DEPLOY) are VALID! \n";

        return TRUE;
    }

    static public function stop ($path, $name, $down = FALSE)
    {
        // No Swarm, `stack rm` já remove os serviços (equivale ao `--down`); os volumes ficam.
        chdir ($path);

        echo "INFO > Checking if stack ". $name ." is deployed...\n";

        echo 'COMMAND > '. self::DOCKER .' stack list --format "{{.Name}}"'."\n";

        exec (self::DOCKER .' stack list --format "{{.Name}}" 2>&1', $stacks, $return);

        if ($return !== 0)
            throw new Exception ("Unable to check deployed stacks");

        if (!in_array ($name, $stacks))
            throw new Exception ("Stack '". $name ."' is not deployed");

        echo "INFO > Stopping application with Docker Swarm... \n";

        echo 'COMMAND > '. self::env ('.env', '.env.io') .' '. self::DOCKER .' stack rm '. $name ."\n";

        exec (''. self::env ('.env', '.env.io') .' '. self::DOCKER .' stack rm '. $name .' 2>&1', $output, $return);

        if ($return !== 0)
        {
            echo implode ("\n", $output) ."\n";

            throw new Exception ('Error when stopping stack of containers with Docker Swarm');
        }
    }

    static public function restart ($path, $name, $upgrade = FALSE, $backup = TRUE, callable $onBackupFailure = NULL)
    {
        chdir ($path);

        // `--upgrade`: renova as imagens (pull e build --pull --no-cache) e as envia ao registro, como no deploy; o `stack
        // deploy` abaixo resolve a tag no registro (`--resolve-image always`, padrão), então as floating também mudam.
        if ($upgrade)
        {
            $valid = self::checkDockerSwarmFile ($path, $name);

            if (!$valid)
                throw new Exception ('Invalid build (docker-compose.yaml) or deploy (.embrapa/swarm/deployment.yaml) files! Please check the configuration (volumes, ports, environment variables, etc.)');

            chdir ($path);

            self::upgradeImages ();

            echo "INFO > Pushing images to the registry... \n";

            echo 'COMMAND > '. self::env ('.env.io') .' '. self::DOCKER_COMPOSE .' push'."\n";

            exec (''. self::env ('.env.io') .' '. self::DOCKER_COMPOSE .' push 2>&1', $output, $return);

            if ($return !== 0)
            {
                echo implode ("\n", $output) ."\n";

                throw new Exception ('Error when pushing images with Docker Compose');
            }

            unset ($return);
            unset ($output);

            // Backup antes de derrubar a stack (ver Orchestrator::backupBefore). Aqui não se confere se há contêiner no
            // ar: num Swarm de vários nós, os contêineres podem estar em outro nó.
            self::backupBefore ($path, $name, 'upgrade', $backup, $onBackupFailure);

            chdir ($path);
        }

        echo "INFO > Checking if stack ". $name ." is deployed...\n";

        echo 'COMMAND > '. self::DOCKER .' stack list --format "{{.Name}}"'."\n";

        exec (self::DOCKER .' stack list --format "{{.Name}}" 2>&1', $stacks, $return);

        if ($return !== 0)
            throw new Exception ("Unable to check deployed stacks");

        if (in_array ($name, $stacks))
        {
            echo "INFO > Stopping application with Docker Swarm... \n";

            echo 'COMMAND > '. self::env ('.env', '.env.io') .' '. self::DOCKER .' stack rm '. $name ."\n";

            exec (''. self::env ('.env', '.env.io') .' '. self::DOCKER .' stack rm '. $name .' 2>&1', $output, $return);

            echo implode ("\n", $output) ."\n";

            if ($return !== 0)
                echo "ERROR > Error when stopping stack of containers with Docker Swarm! \n";

            sleep (10);
        }

        unset ($return);
        unset ($output);

        self::createNetwork ($name);

        echo "INFO > Deploying application stack as '". $name ."' in cluster with Docker Swarm... \n";

        echo 'COMMAND > '. self::env ('.env', '.env.io') .' '. self::DOCKER .' stack deploy -c .embrapa/swarm/deployment.yaml '. $name ."\n";

        exec (''. self::env ('.env', '.env.io') .' '. self::DOCKER .' stack deploy -c .embrapa/swarm/deployment.yaml '. $name .' 2>&1', $output, $return);

        if ($return !== 0)
        {
            echo implode ("\n", $output) ."\n";

            throw new Exception ('Error when deploying stack of containers with Docker Swarm');
        }
    }

    static public function backup ($path, $name)
    {
        self::buildAndRunCliService ('backup', $path, $name);
    }

    // Restore em Swarm: os serviços de CLI rodam como serviço avulso, com o volume do nó onde a tarefa cair (fase 2).
    static public function update ($path, $name, $dryRun = FALSE, $backup = TRUE, callable $onBackupFailure = NULL)
    {
        throw new SkipException ("Update is not supported on Docker Swarm yet (use 'io restart --upgrade')");
    }

    static public function restore ($path, $name, $file)
    {
        throw new SkipException ("Restore is not supported on Docker Swarm yet");
    }

    static public function sanitize ($path, $name)
    {
        self::buildAndRunCliService ('sanitize', $path, $name);
    }

    static public function cleaner ($path, $name, $policy, $dryRun = FALSE)
    {
        return self::rotateBackups ($path, $name, $policy, $dryRun);
    }

    static private function buildAndRunCliService ($service, $path, $prefix)
    {
        if (!in_array ($service, self::CLI_SERVICES))
            throw new Exception ("'". $service ."' is not a CLI service");

        $valid = self::checkDockerSwarmFile ($path, $prefix);

        if (!$valid)
            throw new Exception ('Invalid build (docker-compose.yaml) or deploy (.embrapa/swarm/deployment.yaml) files! Please check the configuration (volumes, ports, environment variables, etc.)');

        chdir ($path);

        if (!file_exists ('.embrapa/swarm/cli/'. $service .'.yaml'))
            throw new SkipException ("Build has no '.embrapa/swarm/cli/". $service .".yaml' file");

        echo "INFO > Checking if stack ". $prefix ." is deployed...\n";

        echo 'COMMAND > '. self::DOCKER .' stack list --format "{{.Name}}"'."\n";

        exec (self::DOCKER .' stack list --format "{{.Name}}" 2>&1', $stacks, $return);

        if ($return !== 0)
            throw new Exception ("Unable to check deployed stacks");

        if (!in_array ($prefix, $stacks))
            throw new Exception ("Stack '". $prefix ."' is not deployed yet");

        echo "INFO > Trying to get configured CLI services... \n";

        echo 'COMMAND > '. self::env ('.env.sh') .' '. self::DOCKER_COMPOSE .' config --services'."\n";

        exec (''. self::env ('.env.sh') .' '. self::DOCKER_COMPOSE .' config --services 2>/dev/null', $services, $return);

        if ($return !== 0)
            throw new Exception ("Unable to get the services in 'docker-compose.yaml'");

        if (!in_array ($service, array_map ('trim', $services)))
            throw new SkipException ("Build has no '". $service ."' service in 'docker-compose.yaml'");

        $out = tempnam ('.embrapa', '_');
        $log = tempnam ('.embrapa', '_');

        echo 'COMMAND > '. self::env ('.env', '.env.sh') .' '. self::DOCKER_COMPOSE .' -f .embrapa/swarm/cli/'. $service .'.yaml config > '. $out .' 2> '. $log ."\n";

        exec (''. self::env ('.env', '.env.sh') .' '. self::DOCKER_COMPOSE .' -f .embrapa/swarm/cli/'. $service .'.yaml config > '. $out .' 2> '. $log, $trash, $return);

        if (!file_exists ($out) || !is_readable ($out))
            throw new Exception ("Unable to load the interpolated '.embrapa/swarm/cli/'. $service .'.yaml'");

        $config = yaml_parse_file ($out);

        if ($config === FALSE || !is_array ($config))
            throw new Exception ("Unable to properly load the interpolated 'docker-compose.yaml'");

        if (!isset ($config ['services']) || !is_array ($config ['services']) || !sizeof ($config ['services']))
            throw new Exception ("No service configured in '.embrapa/swarm/cli/'. $service .'.yaml'");

        $volumes = [];

        if (array_key_exists ('volumes', $config) && is_array ($config ['volumes']))
        {
            foreach ($config ['volumes'] as $name => $volume)
            {
                if (!array_key_exists ('external', $volume) || !(bool) $volume ['external'])
                    throw new Exception ("Volume '". $name ."' is NOT 'external'! See https://docs.docker.com/compose/compose-file/#external-1 for more info");

                $aux = explode ('_', $volume ['name']);

                array_pop ($aux);

                if (implode ('_', $aux) != $prefix)
                    throw new Exception ("Volume '". $name ."' is pointing to '". $volume ['name'] ."'! All mounted volumes must belong to the application context");

                $volumes [] = $name;
            }

            echo "INFO > All external VOLUMEs declared are valid! \n";
        }

        if (!array_key_exists ('networks', $config) || !is_array ($config ['networks']) || sizeof ($config ['networks']) !== 1 ||
            !array_key_exists ('external', $config ['networks'][array_key_first ($config ['networks'])]) || !(bool) $config ['networks'][array_key_first ($config ['networks'])]['external'] ||
            !array_key_exists ('name', $config ['networks'][array_key_first ($config ['networks'])]) || trim ($config ['networks'][array_key_first ($config ['networks'])]['name']) !== $prefix)
            throw new Exception ("There must be ONE, and only one, external network for the entire stack. It must be named '". $prefix ."'. See https://docs.docker.com/compose/networking/ for more info");

        $network = array_key_first ($config ['networks']);

        foreach ($config ['services'] as $name => $s)
        {
            if (!isset ($s ['image']))
                throw new Exception ("Service '". $name ."' has no image! Check '.embrapa/swarm/cli/'. $service .'.yaml'");

            // if (!isset ($s ['networks']) || !is_array ($s ['networks']) ||
            //     sizeof ($s ['networks']) !== 1 || !array_key_exists ($network, $s ['networks']))
            //     throw new Exception ("Service '". $name ."' not referring '". $prefix ."' external network (nicknamed '". $network ."') ! Check '.embrapa/swarm/cli/'. $service .'.yaml'");

            if (isset ($s ['deploy']['mode']))
                throw new Exception ("CLI services cannot be replicated! Remove the deploy mode in service '". $name ."' in '.embrapa/swarm/cli/'. $service .'.yaml'");

            if (!isset ($s ['deploy']['restart_policy']['condition']) || trim ($s ['deploy']['restart_policy']['condition']) !== 'none')
                throw new Exception ("CLI services cannot be restarted! Set the restart policy to 'none' in service '". $name ."' in '.embrapa/swarm/cli/'. $service .'.yaml'");

            if (isset ($s ['deploy']['update_config']) || isset ($s ['deploy']['replicas']) || isset ($s ['deploy']['resources']['reservations']))
                throw new Exception ("CLI services cannot use the 'update_config', 'replicas' or 'resources.reservations' attributes! Remove them from service '". $name ."' in '.embrapa/swarm/cli/'. $service .'.yaml'");

            if (isset ($s ['ports']))
                throw new Exception ("You cannot declare ports to be exposed in a CLI service! Check '.embrapa/swarm/cli/'. $service .'.yaml'");

            if (isset ($s ['volumes']))
                foreach ($s ['volumes'] as $trash => $volume)
                    if (!in_array ($volume ['source'], $volumes))
                        throw new Exception ("Volume named '". $volume ['source'] ."' used by service '". $name ."' is not declared as external in '.embrapa/swarm/cli/'. $service .'.yaml'");
        }

        echo 'COMMAND > '. self::env ('.env.sh') .' '. self::DOCKER_COMPOSE .' build --force-rm --no-cache '. $service ."\n";

        exec (''. self::env ('.env.sh') .' '. self::DOCKER_COMPOSE .' build --force-rm --no-cache '. $service .' 2>&1', $output, $return);

        if ($return !== 0)
        {
            echo implode ("\n", $output) ."\n";

            throw new Exception ("Service '". $service ."' failed to BUILD");
        }

        echo 'COMMAND > '. self::env ('.env.sh') .' '. self::DOCKER_COMPOSE .' push '. $service ."\n";

        exec (''. self::env ('.env.sh') .' '. self::DOCKER_COMPOSE .' push '. $service .' 2>&1', $output, $return);

        if ($return !== 0)
        {
            echo implode ("\n", $output) ."\n";

            throw new Exception ("Unable to push images to the registry");
        }

        $name = $prefix .'_'. $service;

        echo 'COMMAND > '. self::DOCKER .' stack rm '. $name ."\n";

        exec (self::DOCKER .' stack rm '. $name .' 2>&1', $output1, $return1);

        if ($return1 !== 0)
            echo implode ("\n", $output1) ."\n";

        echo 'COMMAND > '. self::env ('.env', '.env.sh') .' '. self::DOCKER .' stack deploy -c .embrapa/swarm/cli/'. $service .'.yaml --prune '. $name ."\n";

        exec (''. self::env ('.env', '.env.sh') .' '. self::DOCKER .' stack deploy -c .embrapa/swarm/cli/'. $service .'.yaml --prune '. $name .' 2>&1', $output2, $return2);

        if ($return2 !== 0)
        {
            echo implode ("\n", $output2) ."\n";

            throw new Exception ("Service '". $service ."' failed to DEPLOY");
        }

        echo "SUCCESS > Service '". $service ."' deployed successfully! \n";
    }

    static public function reference ()
    {
        $buffer  = "https://docs.docker.com/engine/reference/commandline/stack/ \n\n";
        $buffer .= "Attention! To run commands, you need to inject the environment variables of the '.env.io' file. \n";

        return $buffer;
    }
}