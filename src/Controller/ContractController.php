<?php

namespace App\Controller;

use App\Entity\Contract;
use App\Entity\ContractAssignment;
use App\Entity\ContractCharges;
use App\Entity\DirectContract;
use App\Entity\Incapacity;
use App\Entity\License;
use App\Entity\Medicaltest;
use App\Entity\Notification;
use App\Entity\Permission;
use App\Entity\PersonalData;
use App\Entity\Profile;
use App\Entity\Reemployment;
use App\Entity\Requisition;
use App\Entity\User;
use App\Entity\UsersInRequisition;
use App\Entity\WorkHistory;
use App\Service\DateUtilities;
use App\Service\PdfService;
use App\Service\ValidateToken;
use DateTime;
use Doctrine\Persistence\ManagerRegistry;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Serializer\SerializerInterface;
use Doctrine\DBAL\Connection;
use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as WriterXlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class ContractController extends AbstractController
{
	private $dateUtilities;

	public function __construct(DateUtilities $dateUtilities)
	{
		$this->dateUtilities = $dateUtilities;	
	}

    //TODO: HACER TOKEN PARA SUPERUSUARIOS
    public function validateTokenSuper(Request $request): JsonResponse
    {
        $jwtKey = $_ENV['JWT_SECRET'];
        $token = $request->query->get('token');
        try {
            $decodedToken = JWT::decode(trim($token, '"'), new Key($jwtKey, 'HS256'));
        } catch (\Exception $e) {
            return new JsonResponse(false);
        }
        $expirationTime = $decodedToken->exp;
        $isTokenValid = (new DateTime())->getTimestamp() < $expirationTime;
        
        // Validar si el userType es 1 (superusuario)
        $userType = $decodedToken->userType;
        if ($isTokenValid && $userType === 8) {
            return new JsonResponse(['isValid' => true, 'userType' => $userType]);
        } else {
            return new JsonResponse(false);
        }
    }
    
    #[Route('/contract/create-medicalTest', name: 'app_contract_medicalTest')]
    public function create(ManagerRegistry $doctrine, Request $request, MailerInterface $mailer): JsonResponse
    {
        $isValidToken = $this->validateTokenSuper($request)->getContent();
        $entiyManager = $doctrine->getManager();
        $data = json_decode($request->getContent(),true);
    
        if($isValidToken === false){
            return new JsonResponse(['error' => 'Token no válido']);
        }
        else{
            //Trabajador seleccionado
            $user = $entiyManager->getRepository(User::class)->find($data['user']);
            if (!$user) {
                throw $this->createNotFoundException(
                    'No user found for id '.$data['id']
                );
            }
    
            $medicalTest = new Medicaltest();
            $medicalTest -> setCity($data['city']);
            $medicalTest -> setDate(new DateTime($data['date']));
            $medicalTest -> setAddress($data['address']);
            $medicalTest -> setMedicalcenter($data['medicalCenter']); //AMPM SAS
            //$medicalTest -> setHour($data['hour']);
            $medicalTest -> setPhone($data['phone']);
            $medicalTest -> setTypetest($data['typeTest']);
            $medicalTest -> setOcupationalmedicaltest($data['ocupationMedicalTest']);
            $medicalTest -> setState('0');
            $medicalTest -> setUser($user);
            
            $entiyManager->persist($medicalTest);
            $entiyManager->flush();
    
            try{
                $email = (new TemplatedEmail())
                    ->from('sgsst@unicatolicadelsur.edu.co')
                    ->to($user->getEmail())
					->cc('sgsst@unicatolicadelsur.edu.co')
                    ->subject('Asignación de cita médica')
                    ->htmlTemplate('email/medicalTestEmail.html.twig')
                    ->context([
                        'user' => $user,
                        'medicalTest' => $medicalTest
                    ]);  
				$email->getHeaders()->addTextHeader('X-Transport','alternative');       
                $mailer->send($email);
                $message = 'El examén médico fue programado con éxito, se envío un correo con la información a ' . $user->getEmail();
            } catch (\Throwable $th) {
                $message = 'Error al enviar el correo:'.$th->getMessage();
                return new JsonResponse(['status'=>'Error','message'=>$message]);
            }

					return new JsonResponse(['status'=>'Success','code'=>'200','message'=>$message]);
			}
	}

	#[Route('/contract/update-medicalTest',name:'app_contract_medicalTest_update')]
	public function update(ManagerRegistry $doctrine,Request $request, ValidateToken $vToken, MailerInterface $mailer): JsonResponse
	{
			$token = $request->query->get('token');
			$userLogueado = $vToken->getUserIdFromToken($token);
			$data = json_decode($request->getContent(),true);

			$userId = $data['userId'];
			$entiyManager = $doctrine->getManager();
			$medicalTest = $entiyManager->getRepository(Medicaltest::class)->find($data['id']);

			if(!$medicalTest){
					throw $this->createNotFoundException(
							'No medicalTest found for id'.$data['id']
					);
			}

			// Clonar el estado original antes de aplicar los cambios
			$originalMedicalTest = clone $medicalTest;

			$medicalTest -> setCity($data['city']);
			$medicalTest -> setDate(new DateTime($data['date']));
			$medicalTest -> setAddress($data['address']);
			$medicalTest -> setMedicalcenter($data['medicalCenter']);
			$medicalTest -> setPhone($data['phone']);
			$medicalTest -> setTypetest($data['typeTest']);
			$medicalTest -> setOcupationalmedicaltest($data['ocupationMedicalTest']);
			$medicalTest -> setState($data['state']);

			$user = $entiyManager->getRepository(User::class)->find($userId);
			if(!$user){
					throw $this->createNotFoundException(
							'No user found for id'. $userId
					);
			}

			$medicalTest -> setUser($user);

			// Comparar y preparar datos para la plantilla
			$fields = [
				'Ciudad' => [
					'old' => $originalMedicalTest->getCity(),
					'new' => $medicalTest->getCity(),
					'updated' => $originalMedicalTest->getCity() !== $medicalTest->getCity()
				],
				'Fecha' => [
					'old' => $originalMedicalTest->getDate()->format('d/m/Y H:i'),
					'new' => $medicalTest->getDate()->format('d/m/Y H:i'),
					'updated' => $originalMedicalTest->getDate() != $medicalTest->getDate()
				],
				'Dirección' => [
					'old' => $originalMedicalTest->getAddress(),
					'new' => $medicalTest->getAddress(),
					'updated' => $originalMedicalTest->getAddress() !== $medicalTest->getAddress()
				],
				'Centro médico' => [
					'old' => $originalMedicalTest->getMedicalcenter(),
					'new' => $medicalTest->getMedicalcenter(),
					'updated' => $originalMedicalTest->getMedicalcenter() !== $medicalTest->getMedicalcenter()
				],
				'Contacto' => [
					'old' => $originalMedicalTest->getPhone(),
					'new' => $medicalTest->getPhone(),
					'updated' => $originalMedicalTest->getPhone() !== $medicalTest->getPhone()
				],
				'Tipo de examen' => [
					'old' => $originalMedicalTest->getTypetest(),
					'new' => $medicalTest->getTypetest(),
					'updated' => $originalMedicalTest->getTypetest() !== $medicalTest->getTypetest()
				],
				'Examen médico ocupacional' => [
					'old' => $originalMedicalTest->getOcupationalmedicaltest(),
					'new' => $medicalTest->getOcupationalmedicaltest(),
					'updated' => $originalMedicalTest->getOcupationalmedicaltest() !== $medicalTest->getOcupationalmedicaltest()
				]
			];
			$entiyManager = $doctrine->getManager();
			$entiyManager->persist($medicalTest);
			$entiyManager->flush();

			try{
					$email = (new TemplatedEmail())
							->from('sgsst@unicatolicadelsur.edu.co')
							->to($user->getEmail()) //remplazar correo de seguridad y salud
							->cc('sgsst@unicatolicadelsur.edu.co')
							->subject('Actualización Cita Médica')
							->htmlTemplate('email/medicalTestUpdateEmail.html.twig')
							->context([
									'user' => $user,
									'fields' => $fields,
							]);   
					$email->getHeaders()->addTextHeader('X-Transport','alternative');         
					$mailer->send($email);
					$message = 'El examén médico fue actualizado con éxito, se envío un correo con la información a ' . $user->getEmail();
			} catch (\Throwable $th) {
					$message = 'Error al enviar el correo:'.$th->getMessage();
					return new JsonResponse(['status'=>'Error','message'=>$message]);
			}

			return new JsonResponse(['status'=>'Success','code'=>'200','message'=>$message]);

	}

	#[Route('/contract/list-medicalTest',name:'app_contract_medicalTest_list')]
	public function listMedicalTest(ManagerRegistry $doctrine,Request $request, ValidateToken $vToken): JsonResponse
	{
			$token = $request->query->get('token');
			$user = $vToken->getUserIdFromToken($token);
			$entiyManager = $doctrine->getManager();

			$medicalTests = $entiyManager->getRepository(Medicaltest::class)->findAll();
			$response = [];

			foreach($medicalTests as $medicalTest){
					$response[] = [
							'id' => $medicalTest->getId(),
							'city' => $medicalTest->getCity(),
							'date' => $medicalTest->getDate()->format('Y-m-d H:i'),
							'address' => $medicalTest->getAddress(),
							'medicalCenter' => $medicalTest->getMedicalCenter(),
							'phone' => $medicalTest->getPhone(),
							'typeTest' =>$medicalTest->getTypetest(),
							'ocupationMedicalTest' => $medicalTest->getOcupationalmedicaltest(),
							'state' => $medicalTest->getState(),
							'userId'=>$medicalTest->getUser()->getId()

					];
			}
			return new JsonResponse($response);
	}

	#[Route('/contract/list-medicalTestUser/{id}', name:'app_contract_medicaltTest_list_user')]
	public function listMedicalTestUser(ManagerRegistry $doctrine, int $id) : JsonResponse
	{
		$user = $doctrine->getRepository(User::class)->find($id);
		$medicalTest = $doctrine->getRepository(Medicaltest::class)->findBy(['user' => $user]);

		if(empty($medicalTest)){
			return new JsonResponse(['status'=>false,'message' => 'No se encontraron citas medicas']);
		}

		foreach($medicalTest as $medicalTest){
			$response[] = [
					'id' => $medicalTest->getId(),
					'city' => $medicalTest->getCity(),
					'date' => $medicalTest->getDate()->format('Y-m-d H:i'),
					'address' => $medicalTest->getAddress(),
					'medicalCenter' => $medicalTest->getMedicalCenter(),
					'phone' => $medicalTest->getPhone(),
					'typeTest' =>$medicalTest->getTypetest(),
					'ocupationMedicalTest' => $medicalTest->getOcupationalmedicaltest(),
					'state' => $medicalTest->getState(),
					'userId'=>$medicalTest->getUser()->getId()

			];
		}
		return new JsonResponse($response);
	}

	#[Route('/contract/delete-medicalTest/{id}',name:'app_contract_medicalTest_delete')]
	public function delete(ManagerRegistry $doctrine,Request $request, ValidateToken $vToken, int $id): JsonResponse
	{
		$token = $request->query->get('token');
		$user = $vToken->getUserIdFromToken($token);
		$entiyManager = $doctrine->getManager();

		$medicalTest = $entiyManager->getRepository(Medicaltest::class)->find($id);

		if(!$medicalTest){
				throw $this->createNotFoundException(
						'No medicalTest found for id'.$id['id']
				);
		}

		$entiyManager->remove($medicalTest);
		$entiyManager->flush();

		return new JsonResponse(['status' => 'Success', 'code' => '200', 'message' => 'Test Medico Eliminado']);
	}

	//-------------------------------------------------------------------------------
	//-- CONTRACT QUERYS
	#[Route('/contract/create-contract-and-assignment', name:'app_contract_create_contract_and_assignment')]
	public function createContractAndAssignment(ManagerRegistry $doctrine, Request $request): JsonResponse
	{
		$isValidToken = $this->validateTokenSuper($request)->getContent();
		$entityManager = $doctrine->getManager();
		$data = $request->request->all();

		$idContract = $data['idUserContractDirect'];

		$workStart = $data['work_start']; 
		$expirationContract = $data['expiration_contract'];

		if ($isValidToken === false) {
				return new JsonResponse(['error' => 'Token no válido']);
		} else {
			$user = $entityManager->getRepository(User::class)->find($data['user']);
			if (!$user) {
					throw $this->createNotFoundException('No user found for id' . $data['id']);
			}

			$employeeType = json_decode($data['employee_type'], true);
			if (count($employeeType) > 0) {
				$firstEmployeeType = $employeeType[0];
			
				if ($firstEmployeeType === 'AD') {
					$userTypeValue = 1; 
				} elseif ($firstEmployeeType === 'PR') {
					$userTypeValue = 2; 
				} else {
					$userTypeValue = 6;
				}
			}
			$user->setUserType($userTypeValue);

			$contract = new Contract();
			//$contract->setTypeEmployee($data['employee_type']);
			$contract->setTypeContract($data['type_contract']);
			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$workStart)){
					$dateTimeWorkStart = new DateTime($workStart);
					$contract->setWorkStart($dateTimeWorkStart);
			}
			$contract->setInitialContract($data['initial_contract']);
			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$expirationContract)){
					$dateTimeExpirationContract = new DateTime($expirationContract);
					$contract->setExpirationContract($dateTimeExpirationContract);
			}
			$contract->setWorkDedication($data['work_dedication']);
			$contract->setSalary($data['salary']);
			$contract->setWeeklyHours($data['weekly_hours']);
			$contract->setFunctions($data['functions']);
			$contract->setSpecificfunctions($data['specific_functions']);
			$contract->setWorkload($data['workload']);

			$currentYear = date('Y');
			$currentMonth = date('m');

			if ($currentMonth >= '1' && $currentMonth <= '6') {
				$currentPeriod = 'A' . $currentYear;
				$contract->setPeriod('A' . $currentYear);
			} elseif ($currentMonth >= '7' && $currentMonth <= '12') {
				$currentPeriod = 'B' . $currentYear;
				$contract->setPeriod('B' . $currentYear);
			}
		
			$contract->setState(1); //Activo

			$contract->setUser($user);

			$file = $request->files->get('file');
			$identificationUser = $data['identificationUser'];
			$namesUser =$user->getNames()." ".$user->getLastNames();
			
			if ($file instanceof UploadedFile) {
				$folderDestination = $this->getParameter('contract')
											.'/'
											.$identificationUser;
				$fileName = 'contrato_'.$currentYear.'- 1 -'.$namesUser.'.docx';
				try {
						$file->move($folderDestination, $fileName);
						$contract->setContractFile($fileName);
					} catch (\Exception $e) {
						return new JsonResponse(['error' => 'Error al guardar el archivo en el servidor.']);
					}
			}

			$entityManager->persist($contract);
			$entityManager->flush();
			$contractId = $contract->getId(); // Obtener el ID del contrato recién creado
			$contractEntity = $entityManager->getRepository(Contract::class)->find($contractId);

			$contractCharges = json_decode($data['contractCharges'],true);
			$profiles = json_decode($data['profiles'],true);
			// Filtrar los elementos nulos del array
			$profiles = array_filter($profiles, function ($profileId) {
				return $profileId !== null;
			});

			$numAssignments = min(count($contractCharges), count($profiles));

			for ($i = 0; $i < $numAssignments; $i++) {
					$contractChargeId = $contractCharges[$i];
					$profileId = $profiles[$i];

					$contractChargesEntity = $entityManager->getRepository(ContractCharges::class)->find($contractChargeId);
					if (!$contractChargesEntity) {
							throw $this->createNotFoundException('No contract charge found for id ' . $contractChargeId);
					}

					$profile = $entityManager->getRepository(Profile::class)->find($profileId);
					if (!$profile) {
							throw $this->createNotFoundException('No profile found for id ' . $profileId);
					}

					$assignment = new ContractAssignment();
					$assignment->setContract($contractEntity);
					$assignment->setProfile($profile);
					$assignment->setCharge($contractChargesEntity);

					$entityManager->persist($assignment);
			}

			$entityManager->flush();

			$activedReemployment = $doctrine->getRepository(Reemployment::class)->findOneBy([
				'user' => $user,
				'period' => $currentPeriod
			]);
			$activedDirectContract = $doctrine->getRepository(DirectContract::class)->findOneBy([
				'id' => $idContract,
				'period' => $currentPeriod
			]);
			
			$entityManager = $doctrine->getManager();
			
			if ($activedReemployment !== null) {
				$activedReemployment->setState(2);
				$entityManager->persist($activedReemployment);
			}
			
			if ($activedDirectContract !== null) {
				$activedDirectContract->setState(2); //Contrato generado
				$entityManager->persist($activedDirectContract);
			}
			
			// Persistir y guardar cambios solo una vez
			$entityManager->flush();
			

			return new JsonResponse(['status' => 'Success', 'Code' => '200', 'message' => 'Contrato y asignación generados con éxito']);
		}
	}

	// Subir archivo pdf del contrato con el id del mismo
	#[Route('/contract/save-contract-file', name:'app_save_contract_file')]
	public function SaveContractFile(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken) : JsonResponse
	{
		$token = $request->query->get('token');
		$entityManager = $doctrine->getManager();
		$userLogueado = $vToken->getUserIdFromToken($token);

		$data = $request->request->all();
		$userId = intval($data['userId']);
		$user = $doctrine->getRepository(User::class)->find($userId);

		$currentYear = date('Y');
		$currentMonth = date('m');

		if ($currentMonth >= '1' && $currentMonth <= '6') {
			$period = 'A' . $currentYear;
		} elseif ($currentMonth >= '7' && $currentMonth <= '12') {
			$period = 'B' . $currentYear;
		}

		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{
			$contract = $entityManager->getRepository(Contract::class)->find($data['idContract']);
			$file = $request->files->get('file');
			$identificationUser = $data['identificationUser'];
			//$namesUser = $data['user']; 
			$fileName = $data['fileName'];

			// Reemplazar espacios en blanco por guiones bajos en el nombre del archivo
			$fileName = str_replace(' ', '_', $fileName);
						
			if ($file instanceof UploadedFile) {
				$folderDestination = $this->getParameter('contract')
											.'/'
											.$identificationUser;
				//$fileName = 'contrato_'.$period.'- 1 -'.$namesUser.'.pdf';
				try {
						$file->move($folderDestination, $fileName);
						$contract->setContractFilePdf($fileName);
					} catch (\Exception $e) {
						return new JsonResponse(['error' => 'Error al guardar el archivo en el servidor.']);
					}
			}

			$entityManager->persist($contract);
			$entityManager->flush();

			$reemployment = $entityManager->getRepository(Reemployment::class)->findOneBy([
				'user' => $user,
				'period' => $period
			]);
			
			$activedDirectContract = $doctrine->getRepository(DirectContract::class)->findOneBy([
				'id' => $data['idDirectContract']]);
			
			if($reemployment !== null){
				$reemployment->setStateContract(1); //Archivo Cargado
				$entityManager->persist($reemployment);
			}

			if($activedDirectContract !== null){
				$activedDirectContract->setStateContract(1); //Archivo Cargado
				$entityManager->persist($activedDirectContract);
			}

			$entityManager->flush();
			
			return new JsonResponse(['status' => 'Success', 'Code' => '200', 'message' => 'Contrato cargado correctamente']);
		}
	}

	#[Route('/contract/read-contract/{id}', name:'app_read_contract')]
	public function readContract(ManagerRegistry $doctrine, int $id): JsonResponse
	{
		$user = $doctrine->getRepository(User::class)->find($id);
        if (!$user) {
            return new JsonResponse(['status' => false, 'message' => 'No se encontró el usuario']);
        }
        $contracts = $doctrine->getRepository(Contract::class)->findBy(['user' => $user]);

        if (empty($contracts)) {
            return new JsonResponse(['status' => false, 'message' => 'No se encontraron contratos para este usuario']);
        }

		$contractData = [];
        foreach ($contracts as $contract) {
            // Obtener todas las asignaciones del contrato actual
            $assignmentContract = $doctrine->getRepository(ContractAssignment::class)->findBy(['contract' => $contract->getId()]);

            $assignmentsProfiles = [];
            $assignmentsCharges = [];
            foreach ($assignmentContract as $assignment) {
                $profile = $assignment->getProfile();
                $charge = $assignment->getCharge();

                if ($profile) {
                    $assignmentsProfiles[] = [
                        'id' => $profile->getId(),
                        'name' => $profile->getName(),
                        // Agregar más campos del perfil según tu modelo
                    ];
                }

                if ($charge) {
                    $assignmentsCharges[] = [
                        'id' => $charge->getId(),
                        'name' => $charge->getName(),
                        // Agregar más campos del cargo según tu modelo
                    ];
                }
            }

            $contractData[] = [
                'contract' => [
                    'id' => $contract->getId(),
                    'type_contract' => $contract->getTypeContract(),
                    'work_start' => $contract->getWorkStart()->format('Y-m-d'),
                    'initial_contract' => $contract->getInitialContract(),
                    'expiration_contract' => $contract->getExpirationContract()->format('Y-m-d'),
                    'work_dedication' => $contract->getWorkDedication(),
                    'salary' => $contract->getSalary(),
                    'weekly_hours' => $contract->getWeeklyHours(),
                    'functions' => $contract->getFunctions(),
                    'specific_functions' => $contract->getSpecificFunctions(),
                    'contract_file' => $contract->getContractFile(),
					'contract_file_pdf' => $contract->getContractFilePdf(),
                    // Agregar más campos del contrato según tu modelo
                ],
                'assignmentsProfiles' => $assignmentsProfiles,
                'assignmentsCharges' => $assignmentsCharges,
            ];
        }

        return new JsonResponse([
            'status' => true,
            'contract_data' => $contractData,
        ]); 
	}
	//--------------------------------------------------------------------------------------------
	//--------------------------------------------------------------------------------------------
	//----------------- CONTRATOS VIGENTES
	#[Route('/contract/read-contract-current/{id}', name:'app_read_contract_current')]
	public function readContractCurrent(ManagerRegistry $doctrine, int $id): JsonResponse
	{
		$user = $doctrine->getRepository(User::class)->find($id);
        if (!$user) {
            return new JsonResponse(['status' => false, 'message' => 'No se encontró el usuario']);
        }

		$query = $doctrine->getManager()->createQueryBuilder();
		$query
			->select('c')
			->from('App\Entity\Contract', 'c')
			->where('c.expirationContract >= :expirationDate')
			->andWhere('c.user = :user')
			->setParameters(array('expirationDate'=> date('Y-m-d'), 'user' => $user));
		$contracts = $query->getQuery()->getResult();
        if (empty($contracts)) {
            return new JsonResponse(['status' => false, 'message' => 'No se encontraron contratos para este usuario']);
        }

        foreach ($contracts as $contract) {
            // Obtener todas las asignaciones del contrato actual
            $assignmentContract = $doctrine->getRepository(ContractAssignment::class)->findBy(['contract' => $contract->getId()]);

            $assignmentsProfiles = [];
            $assignmentsCharges = [];
			$assignmentInmmediateBoss=[];
            foreach ($assignmentContract as $assignment) {
                $profile = $assignment->getProfile();
                $charge = $assignment->getCharge();
				$inmmediateBoss = $assignment->getInmmediateBoss();

                if ($profile) {
                    $assignmentsProfiles[] = [
                        'id' => $profile->getId(),
                        'name' => $profile->getName(),
                        // Agregar más campos del perfil según tu modelo
                    ];
                }

                if ($charge) {
                    $assignmentsCharges[] = [
                        'id' => $charge->getId(),
                        'name' => $charge->getName(),
                        // Agregar más campos del cargo según tu modelo
                    ];
                }

				if($inmmediateBoss){
					$assignmentInmmediateBoss[]=[
						'id' => $inmmediateBoss->getId(),
						'names' => $inmmediateBoss->getNames().' '.$inmmediateBoss->getLastNames(),
						'identification'=>$inmmediateBoss->getIdentification()
					];
				}
            }

            $contractData[] = [
                'contract' => [
                    'id' => $contract->getId(),
                    'type_contract' => $contract->getTypeContract(),
                    'work_start' => $contract->getWorkStart()->format('Y-m-d'),
                    'initial_contract' => $contract->getInitialContract(),
                    'expiration_contract' => $contract->getExpirationContract()->format('Y-m-d'),
                    'work_dedication' => $contract->getWorkDedication(),
                    'salary' => $contract->getSalary(),
                    'weekly_hours' => $contract->getWeeklyHours(),
                    'functions' => $contract->getFunctions(),
                    'specific_functions' => $contract->getSpecificFunctions(),
                    'contract_file' => $contract->getContractFile(),
					'contract_file_pdf' => $contract->getContractFilePdf(),
                    'state' => $contract->getState(),
					'period' => $contract->getPeriod(),
					'userIdentification' => $contract->getUser()->getIdentification(),
					'idUser' => $contract->getUser()->getId()
                ],
                'assignmentsProfiles' => $assignmentsProfiles,
                'assignmentsCharges' => $assignmentsCharges,
				'inmmediateBoss' => $assignmentInmmediateBoss
            ];
        }

        return new JsonResponse([
            'status' => true,
            'contract_data' => $contractData,
        ]); 
	}
	//--------------------------------------------------------------------------------------------
	//--------------------------- ALL CONTRACTS --------------------------------------------------
	#[Route('/contract/get-all-contracts', name:'app_get_all_contracts')]
	public function allContracts(ManagerRegistry $doctrine, Request $request): JsonResponse
	{
		$token = $request->query->get('token');
		$data = $request->request->all();

		$period = $data['period'];

		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{
						
			if(!$period){
				throw new \Exception('Periodo no válido'); 
			}

			$contracts = $doctrine->getRepository(Contract::class)->findBy([
    			'period' => $period,
			]);
			if(empty($contracts)){
			return new JsonResponse(['status'=>false, 'message'=>'No se encontraton contratos solicitados']);
			}
			foreach($contracts as $contract){
				$user = $contract->getUser();
				$assignmentContract = $doctrine->getRepository(ContractAssignment::class)->findBy(['contract' => $contract->getId()]);

            	$assignmentsProfiles = [];
            	$assignmentsCharges = [];
            	foreach ($assignmentContract as $assignment) {
                	$profile = $assignment->getProfile();
                	$charge = $assignment->getCharge();

					if ($profile) {
						$assignmentsProfiles[] = [
							'id' => $profile->getId(),
							'name' => $profile->getName(),
							// Agregar más campos del perfil según tu modelo
						];
					}

					if ($charge) {
						$assignmentsCharges[] = [
							'id' => $charge->getId(),
							'name' => $charge->getName(),
							// Agregar más campos del cargo según tu modelo
						];
					}
            	}
				$contractData[] = [
					'contract' => [
						'id' => $contract->getId(),
						'type_contract' => $contract->getTypeContract(),
						'work_start' => $contract->getWorkStart()->format('Y-m-d'),
						'initial_contract' => $contract->getInitialContract(),
						'expiration_contract' => $contract->getExpirationContract()->format('Y-m-d'),
						'work_dedication' => json_decode($contract->getWorkDedication(), true),
						'salary' => $contract->getSalary(),
						'weekly_hours' => $contract->getWeeklyHours(),
						'functions' => $contract->getFunctions(),
						'specific_functions' => $contract->getSpecificFunctions(),
						'period' => $contract->getPeriod(),
						'state' => $contract->getState(),
						'contract_file' => $contract->getContractFile(),
						'contract_file_pdf' => $contract->getContractFilePdf(),
						// Agregar más campos del contrato según tu modelo
						'user' => $user->getNames().' '.$user->getLastNames(),
						'userId' => $user->getId(),
						'specialUser' => $user->getSpecialUser(),
						'identification' => $user->getIdentification(),
						'email' => $user->getEmail(),
						'phone' => $user->getPhone()
					],
					'assignmentsProfiles' => $assignmentsProfiles,
					'assignmentsCharges' => $assignmentsCharges,
					];
				}
			}
        return new JsonResponse([
            'status' => true,
            'contract_data' => $contractData,
        ]); 
	}
	//--------------------------------------------------------------------------------------------
	#[Route('/contract/work-history', name:'app_contract_work_history')]
	public function addWorkHistory(ManagerRegistry $doctrine, Request $request) : JsonResponse
	{
		$isValidToken = $this->validateTokenSuper($request)->getContent();
		$entityManager = $doctrine->getManager();
		$data = $request->request->all();

		$dateDocument = $data['dateDocumentInitial'];
		$dateDocumentFinal = $data['dateDocumentFinal'];

		if($isValidToken === false){
			return new JsonResponse(['error' => 'Token no válido']);
		}else{
			$user = $entityManager->getRepository(User::class)->find($data['user']);
			if(!$user){
				throw $this->createNotFoundException(
					'No user found for id'.$data['id']
				);
			}
			$workHistory = new WorkHistory();
			
			$addToTypeDocument = '';
			switch (true) {
				case isset($data['typeOtroSi']) :
					$addToTypeDocument = $data['typeOtroSi'];
					break;
				case isset($data['typeAfiliaciones']):
					$addToTypeDocument = $data['typeAfiliaciones'];
					break;
				case isset($data['typeExamenMedico']):
					$addToTypeDocument = $data['typeExamenMedico'];
					break;
				case isset($data['other_document']):
					$addToTypeDocument = $data['other_document'];
					break;
			}

			if($addToTypeDocument !== '') {
				$typeDocument = $data['typeDocument'] . '-' . $addToTypeDocument;
			} else {
				$typeDocument = $data['typeDocument'];
			}

			$workHistory->setTypeDocument($typeDocument);
			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$dateDocument)){
				$dateTimeDocument = new DateTime($dateDocument);
				$workHistory->setDateDocumentInitial($dateTimeDocument);
			}
			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$dateDocumentFinal)){
				$dateTimeDocumentFinal = new DateTime($dateDocumentFinal);
				$workHistory->setDateDocumentFinal($dateTimeDocumentFinal);
			}

			if(isset($data['description'])){
				$workHistory->setDescription($data['description']);
			}
			$workHistory->setNewCharge($data['newCharge'] ?? NULL);
			$workHistory->setNewProfile($data['newProfile']?? NULL);
			$workHistory->setNewWorkDedication($data['newWorkDedication']?? NULL);
			$workHistory->setNewDuration($data['newDuration']?? NULL);
			$workHistory->setNewSalary($data['newSalary']?? NULL);
			$workHistory->setNewWeeklyHours($data['newWeeklyHours']?? NULL);
			if(isset($data['newHourPermits'])){
				$hourString = $data['newHourPermits'];
				$hourDateTime = DateTime::createFromFormat('H:i', $hourString);
				$workHistory->setHour($hourDateTime);
			}else{
				$workHistory->setHour(NULL);
			}

			$workHistory->setUser($user);

			$file = $request->files->get('documentPdf');
			$nameFile = $data['fileName'];
			$identificationUser = $data['identificationUser'];

			if($file instanceof UploadedFile){
				$folderDestination = $this->getParameter('contract').'/'.$identificationUser;
				$fileName = $identificationUser.'_'.time().'_'.$nameFile;
				try{
					$file->move($folderDestination,$fileName);
					$workHistory->setDocumentPdf($fileName);
				}catch(\Exception $e) {
					return new JsonResponse(['error' => 'Error al guardar el archivo en el servidor.']);
				}
			}

			$entityManager->persist($workHistory);
			$entityManager->flush();
		}

		return new JsonResponse(['status'=>'Success','message'=>'Historia laboral creada con éxito']);
	}

	#[Route('/contract/list-work-history/{id}',name:'app_contract_list_work_history')]
	public function listWorkHistory(ManagerRegistry $doctrine, int $id) : JsonResponse
	{
		$user = $doctrine->getRepository(User::class)->find($id);
		if (!$user) {
            return new JsonResponse(['status' => false, 'message' => 'No se encontró el usuario']);
        }
		$workHistorys = $doctrine->getRepository(WorkHistory::class)->findBy(['user'=>$user]);
		if(empty($workHistorys)){
			return new JsonResponse(['status'=>false,'message'=>'No se encontró historia laboral para el usuario']);
		}

		$workHistoryData = [];
		foreach($workHistorys as $workHistory){
			$workHistoryData[] = [
				'id' => $workHistory->getId(),
				'type_document' => $workHistory->getTypeDocument(),
				'new_charge' => $workHistory->getNewCharge(),
				'new_profile' => $workHistory->getNewProfile(),
				'new_work_dedication' => $workHistory->getNewWorkDedication(),
				'date_document_initial' => $workHistory->getDateDocumentInitial() ? $workHistory->getDateDocumentInitial()->format('Y-m-d') : NULL,
				'date_document_final' => $workHistory->getDateDocumentFinal() ? $workHistory->getDateDocumentFinal()->format('Y-m-d') : NULL,
				'new_duration' => $workHistory->getNewDuration(),
				'new_salary' => $workHistory->getNewSalary(),
				'new_weekly_hours' => $workHistory->getNewWeeklyHours(),
				'hour' => $workHistory->getHour() ? $workHistory->getHour()->format('H:i') : NULL,
				'description' => $workHistory->getDescription(),
				'document_pdf' => $workHistory->getDocumentPdf()
			];
		}
		return new JsonResponse(['work_history_data' => $workHistoryData]);
	}
	//--------------------------------------------------------------------------------------------
	#[Route('/contract/list-charges', name:'app_contract_list_charges')]
	public function listCharges(ManagerRegistry $doctrine, SerializerInterface $serializer) : JsonResponse
	{
		$charges = $doctrine->getRepository(ContractCharges::class)->findAll();
		$serializerAllCharges = $serializer->serialize($charges,'json');
		if(empty($charges)){ return new JsonResponse(['status'=>false,'message'=>'No se encontró lista de niveles']);}
		return new JsonResponse($serializerAllCharges,200,[],true);
	}

	#[Route('/contract/get-AllProfiles', name: 'app_get_AllProfiles')]
	public function getAllProfiles(ManagerRegistry $doctrine, SerializerInterface $serializer): JsonResponse
	{
		$allProfiles = $doctrine->getRepository(Profile::class)->findAll();
		$serializerAllProfiles = $serializer->serialize($allProfiles,'json');
		if(empty($allProfiles)){ return new JsonResponse(['status'=>false,'message'=>'No se encontró lista de cargos']);}
		return new JsonResponse($serializerAllProfiles,200,[],true);
	}

	#[Route('/contract/get-profiles-charges', name: 'app_get_profiles_charges')]
	public function getProfilesCharges(Request $request, Connection $connection): JsonResponse
	{
		$contractChargeId = $request->query->get('contractChargeId');
		$sql = "
				SELECT p.id, p.charge, p.functions, c.type_employee, c.name, p.name
				FROM profile p
				JOIN contract_charges c ON JSON_CONTAINS(p.charge, CAST(c.id AS CHAR), '$')
				WHERE c.id = :contractChargeId;
		";
		$results = $connection->executeQuery($sql, ['contractChargeId' => $contractChargeId])->fetchAllAssociative();
		return new JsonResponse($results);
	}
	//--------------------------------------------------------------------------------------------
	// PERMISOS Y LICENCIAS.
	#[Route('/contract/create-permission', name:'app_contract_create_permission')]
	public function createPermission( ManagerRegistry $doctrine,Request $request, MailerInterface $mailer): JsonResponse
	{
		$isValidToken = $this->validateTokenSuper($request)->getContent();
		$entityManager = $doctrine->getManager();
		$data = $request->request->all();
		if($isValidToken === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{
			$user = $entityManager->getRepository(User::class)->find($data['user']);
			$emailUser = $user->getEmail();
			if (!$user) {
					throw $this->createNotFoundException('No user found for id' . $data['id']);
			}
			$permission = new Permission();
			$solicitudeDate = new DateTime();
			$permission -> setSolicitudeDate($solicitudeDate);

			$permission -> setTypePermission($data['type_permission'] );
			$permission -> setTypeFlexibility($data['type_flexibility'] ?? NULL);
			$permission -> setTypeCompensation($data['type_compensation'] ?? NULL );
			$permission -> setTypeDatePermission($data['type_date_permission'] );
			$permission -> setReason($data['reason']);
			
			$permission -> setDatesArray($data['datesArray']);
			$permission -> setDatesCompensation($data['datesCompensation']);
			$permission -> setState(0);
			$permission -> setUser($user);

			$file = $request->files->get('support_pdf');
			if(isset($file)){
				$nameFile = $data['fileName'];
				$identificationUser = $data['identificationUser'];
	
				if($file instanceof UploadedFile){
					$folderDestination = $this->getParameter('contract').'/'.$identificationUser;
					$fileName = $identificationUser.'_'.time().'_'.$nameFile;
					try{
						$file->move($folderDestination,$fileName);
						$permission->setSupportPdf($fileName);
					}catch(\Exception $e){
						return new JsonResponse(['error' => 'Error al solicitar el permiso']);
					}
				}
			}else{
				$permission->setSupportPdf('Sin soporte');
			}

			date_default_timezone_set('America/Bogota');
			$addToHistory = json_encode(array(array(
				'user' => $user->getId(),
				'responsible' => $user->getSpecialUser(),
				'state' => 0,
				'message' => 'El permiso fue solicitado por '.$user->getNames()." ".$user->getLastNames(),
				'date' => date('Y-m-d H:i:s'),
			)));
			$permission->setHistory($addToHistory);

			$entityManager->persist($permission);
			$entityManager->flush();

			$immediateBossArray = json_decode($data['arrayImmediateBoss'],true);
			// $immediateBossIds = [];

			foreach ($immediateBossArray as $boss) {
				$bossID = $boss['id'];
				$immediateBossUser = $doctrine->getRepository(User::class)->find($bossID);
				$emailBossUser = $immediateBossUser->getEmail();
				$newNotification = new Notification();
				$newNotification->setSeen(0);
				$newNotification->setUser($immediateBossUser);
				$newNotification->setMessage('Solicita la aprobación de un permiso');
				
				$relatedEntity = array(
					'id' => $permission->getId(),
					'applicantId'=>$user->getId(),
					'applicantName' => $user->getNames() . " " . $user->getLastNames(),
					'entity' => 'permission'    
				);
				$newNotification->setRelatedEntity(json_encode($relatedEntity));
				
				$entityManager->persist($newNotification);
			}

			// try{
			// 	$email = (new TemplatedEmail())
			// 			->from($user->getEmail())
			// 			->to($emailBossUser,'auxiliar2.oasic@unicatolicadelsur.edu.co') //remplazar correo de seguridad y salud
			// 			->cc('sgsst@unicatolicadelsur.edu.co')
			// 			->subject('Solicitud de Permiso')
			// 			->htmlTemplate('email/permissionEmail.html.twig')
			// 			->context([
			// 					'user' => $immediateBossUser,
			// 					'fields' => $permission,
			// 			]);   
			// 	$email->getHeaders()->addTextHeader('X-Transport','alternative');         
			// 	$mailer->send($email);
			// 	$message = 'El examén médico fue actualizado con éxito, se envío un correo con la información a ' . $user->getEmail();
			// } catch (\Throwable $th) {
			// 	$message = 'Error al enviar el correo:'.$th->getMessage();
			// 	return new JsonResponse(['status'=>'Error','message'=>$message]);
			// }

			$entityManager->flush();

		}

		return new JsonResponse(['status'=>'Success','message'=>'Permiso solicitado con éxito']);
	}

	//-------LISTAR PERMISO CON EL ID DEL USUARIO
	#[Route('contract/list-permission/{id}', name:'app_contract_list_permission')]
	public function listPermission(ManagerRegistry $doctrine, int $id): JsonResponse
	{
		$user = $doctrine->getRepository(User::class)->find($id);
		if(!$user){
			return new JsonResponse(['status' => false, 'message' => 'No se encontró el usuario']);
		}
		$permissions = $doctrine->getRepository(Permission::class)->findBy(['user'=>$user]);
		if(empty($permissions)){
			return new JsonResponse(['status'=>false,'message'=>'No se encontró ninguna solicitud de permisos']);
		}

		$permissionData = [];
		foreach($permissions as $permission){
			$user = $permission->getUser();
			$compensation = $permission->getDatesCompensation();
			if($compensation === '[]'){
				$compensation = 'Sin fechas de compensación';
			}
			$datesArray = json_decode($permission->getDatesArray(),true);
			foreach($datesArray as &$dateItem){
				$startHour = new DateTime($dateItem['start_hour']);
				$finalHour = new DateTime($dateItem['final_hour']);
				$dateItem['start_hour'] = $startHour->format('h:i A');
				$dateItem['final_hour'] = $finalHour->format('h:i A');
			}
			$datesCompensation = json_decode($permission->getDatesCompensation(),true);
			foreach($datesCompensation as &$dataItemCompensation){
				$startHourCompensation = new DateTime($dataItemCompensation['startHourCompensation']);
				$finalHourCompensation = new DateTime($dataItemCompensation['finalHourCompensation']);
				$dataItemCompensation['startHourCompensation'] = $startHourCompensation->format('h:i A');
				$dataItemCompensation['finalHourCompensation'] = $finalHourCompensation->format('h:i A');
			}
			$permissionData[] = [
				'permission' => [
					'id' => $permission->getId(),
					'solicitude_date' => $permission->getSolicitudeDate()->format('Y-m-d'),
					'type_permission' => $permission->getTypePermission(),
					'type_flexibility' => $permission->getTypeFlexibility(),
					'type_compensation' => $permission->getTypeCompensation(),
					'reason' => $permission->getReason(),
					'support_pdf' => $permission->getSupportPdf(),
					'state' => $permission->getState(),
					'history' => $permission->getHistory(),
					'username' => $user->getNames().' '.$user->getLastNames(),
					'userIdentification' => $user->getIdentification()
				],
				'datesArray' => $datesArray,
				'datesCompensation' => $datesCompensation
			];
		}
		return new JsonResponse(['status'=>true, 'permission'=>$permissionData]);
	}
	//----------------------------------------------------------------------------------------
	//-------LISTAR PERMISO CON EL ID DEL PERMISO
	#[Route('contract/get-permission/{id}', name:'app_contract_get_permission')]
	public function getPermission(ManagerRegistry $doctrine, int $id): JsonResponse
	{
		$permission = $doctrine->getRepository(Permission::class)->find($id);

		if (!$permission) {
			return new JsonResponse(['status' => false, 'message' => 'No se encontró el permiso']);
		}

		$user = $permission->getUser();
		$compensation = $permission->getDatesCompensation();
		if($compensation === '[]'){
			$compensation = 'Sin fechas de compensación';
		}

		$datesArray = json_decode($permission->getDatesArray(),true);
		foreach($datesArray as &$dateItem){
			$startHour = new DateTime($dateItem['start_hour']);
			$finalHour = new DateTime($dateItem['final_hour']);
			$dateItem['start_hour'] = $startHour->format('h:i A');
			$dateItem['final_hour'] = $finalHour->format('h:i A');
		}
		$datesCompensation = json_decode($permission->getDatesCompensation(),true);
		foreach($datesCompensation as &$dataItemCompensation){
			$startHourCompensation = new DateTime($dataItemCompensation['startHourCompensation']);
			$finalHourCompensation = new DateTime($dataItemCompensation['finalHourCompensation']);
			$dataItemCompensation['startHourCompensation'] = $startHourCompensation->format('h:i A');
			$dataItemCompensation['finalHourCompensation'] = $finalHourCompensation->format('h:i A');
		}

		$permissionData = [
			'permission' => [
				'id' => $permission->getId(),
				'solicitude_date' => $permission->getSolicitudeDate()->format('Y-m-d'),
				'type_permission' => $permission->getTypePermission(),
				'type_flexibility' => $permission->getTypeFlexibility(),
				'type_compensation' => $permission->getTypeCompensation(),
				'reason' => $permission->getReason(),
				'support_pdf' => $permission->getSupportPdf(),
				'state' => $permission->getState(),
				'history' => $permission->getHistory(),
				'username' => $user->getNames().' '.$user->getLastNames(),
				'idUser' => $user->getId(),
				'userIdentification' => $user->getIdentification()
			],
			'datesArray' => $datesArray,
			'datesCompensation' => $datesCompensation
		];
		return new JsonResponse(['status'=>true, 'permission'=>$permissionData]);
	}

	#[Route('contract/delete-permission/{id}', name:'app_delete_permission')]
	public function deletePermission(ManagerRegistry $doctrine, Request $request, int $id): JsonResponse
	{
		$token = $request->query->get('token');
		$entityManager = $doctrine->getManager();
		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{	
			$permission = $entityManager->getRepository(Permission::class)->find($id);
			if(!$permission){
				throw $this->createNotFoundException(
					'No permission found for id'.$id['id']
				);	
			}

			$entityManager->remove($permission);
			$entityManager->flush();
		}

		return new JsonResponse(['status' => 'Success', 'code' => '200', 'message' => 'permiso eliminado']);
	}

	#[Route('contract/approve-permission', name:'app_approve_permission')]
	public function approvePermission(ManagerRegistry $doctrine, ValidateToken $vToken, Request $request): JsonResponse
	{
		$token = $request->query->get('token');
		$permissionId = $request->query->get('permissionId');
		$notificationId = $request->query->get('notificationId');
		$applicant = $request->query->get('applicant');
		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$permission = $doctrine->getRepository(Permission::class)->find($permissionId);
	
		if($permission === NULL){
			return new JsonResponse(['message'=>'No existe un permiso'],400,[]);
		}
		$newStateForPermission = 0;
		$newNotification = new Notification();
		$newNotification->setSeen(0);
		$userNames = $doctrine->getRepository(User::class)->find($applicant);
	
		$userNames= $userNames->getNames();
		$relatedEntity = array(
			'id' => $permissionId,
			'applicantId'=>$applicant,
			'applicantName'=>$userNames,
			'entity'=>'permission'
		);
		$newNotification->setRelatedEntity(json_encode($relatedEntity));
		switch($specialUser){
			case 'CTH':
				$newStateForPermission = 2;
				$userWhoMadePermission = $permission->getUser();

				$newNotification->setUser($userWhoMadePermission);
				$newNotification->setMessage('Revisión de permiso finalizada.');
				$newNotification->setSeen(1);
				break;
			default:
				$newStateForPermission = 1;
				$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'CTH','userType' => 8]);
                $newNotification->setUser($userForNotification);
                $newNotification->setMessage('solicita la aprobación de un permiso por parte de Talento Humano');
				break;
		}
		$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
		$notification->setSeen(1);
		$permission->setState($newStateForPermission);
		$history = $permission->getHistory();
		date_default_timezone_set('America/Bogota');
		$addToHistory = json_encode(array(
			'user' => $user->getId(),
			'responsible' => $user->getSpecialUser() ?? $user->getNames(),
			'state' => $newStateForPermission,
			'message' => 'El permiso fue aprobado por '.$user->getNames()." ".$user->getLastNames(),
			'date' => date('Y-m-d H:i:s'),
		));
		$newHistory = rtrim($history, ']').','.$addToHistory.']';
		$permission->setHistory($newHistory);
		$entityManager = $doctrine->getManager();
		$entityManager->persist($newNotification);
		$entityManager->flush();
		return new JsonResponse(['message'=> 'Se ha aprobado el permiso con el id'. $permissionId]);
		
	}
	#[Route('contract/reject-permission', name:'app_reject_permission')]
	public function rejectPermission(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
	{
		$token= $request->query->get('token');
		$permissionId = $request->query->get('permissionId');
		$notificationId = $request->query->get('notificationId');
		$rejectText = $request->request->get('rejectText');
		$applicant = $request->query->get('applicant');
		
		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$permission = $doctrine->getRepository(Permission::class)->find($permissionId);
		if($permission === NULL){
			return new JsonResponse(['message'=>'No existe ningun permiso solicitado'],400,[]);
		}
		$newNotification = new Notification();
		$newNotification->setSeen(0);
		$userNames = $doctrine->getRepository(User::class)->find($applicant);
	
		$userNames= $userNames->getNames();
		$relatedEntity = array(
			'id' => $permissionId,
			'applicantId' => $applicant,
			'applicantName' => $userNames,
			'entity' => 'permission'	
		);

		$newNotification->setRelatedEntity(json_encode($relatedEntity));
		switch($specialUser){
			case 'CTH':
				$newNotification->setMessage('Permiso rechazado por Talento humano');
				$userWhoMadePermission = $permission->getUser();
				$newNotification->setUser($userWhoMadePermission);
				$newNotification->setSeen(1);
				break;
			default:
                $newNotification->setMessage('Permiso rechazado por Jefe inmediato');
				$userWhoMadePermission = $permission->getUser();
				$newNotification->setUser($userWhoMadePermission);
				break;
		}
		$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
		$notification->setSeen(1);
		$permission->setState(3);
		$history = $permission->getHistory();
		date_default_timezone_set('America/Bogota');
		$addToHistory = json_encode(array(
			'user' => $user->getId(), 
			'responsible' => $user->getSpecialUser(),
			'state' => 3,
			'message' => 'El permiso fue rechazado por'.$user->getNames()." ".$user->getLastNames(),
			'userInput' => $rejectText,
            'date' => date('Y-m-d H:i:s'),
		));
		$newHistory= rtrim($history, ']').','.$addToHistory.']';
		$permission->setHistory($newHistory);
		$entityManager = $doctrine->getManager();
		$entityManager->persist($newNotification);
        $entityManager->flush();
        return new JsonResponse(['message' => 'Se ha rechazado este permiso con el id '.$permissionId], 200, []);
	}
	#[Route('contract/all-permissions',name:'app_contract_all_permissions')]
	public function allPermissions(ManagerRegistry $doctrine) : JsonResponse
	{
		$permissionData = [];
		$permissions = $doctrine->getRepository(Permission::class)->findAll();
		if(empty($permissions)){
			return new JsonResponse(['status'=>false, 'message'=>'No se encontraron permisos solicitados']);
		}
		foreach($permissions as $permission){
			$user = $permission->getUser();
			$compensation = $permission->getDatesCompensation();
			if($compensation === '[]'){
				$compensation = 'Sin fechas de compensación';
			}
			$datesArray = json_decode($permission->getDatesArray(),true);
			foreach($datesArray as &$dateItem){
				$startHour = new DateTime($dateItem['start_hour']);
				$finalHour = new DateTime($dateItem['final_hour']);
				$dateItem['start_hour'] = $startHour->format('h:i A');
				$dateItem['final_hour'] = $finalHour->format('h:i A');
			}
			$datesCompensation = json_decode($permission->getDatesCompensation(),true);
			foreach($datesCompensation as &$dataItemCompensation){
				$startHourCompensation = new DateTime($dataItemCompensation['startHourCompensation']);
				$finalHourCompensation = new DateTime($dataItemCompensation['finalHourCompensation']);
				$dataItemCompensation['startHourCompensation'] = $startHourCompensation->format('h:i A');
				$dataItemCompensation['finalHourCompensation'] = $finalHourCompensation->format('h:i A');
			}
			$permissionData[] = [
				'permission' => [
					'id' => $permission->getId(),
					'solicitude_date' => $permission->getSolicitudeDate()->format('Y-m-d'),
					'type_permission' => $permission->getTypePermission(),
					'type_flexibility' => $permission->getTypeFlexibility(),
					'type_compensation' => $permission->getTypeCompensation(),
					'reason' => $permission->getReason(),
					'support_pdf' => $permission->getSupportPdf(),
					'state' => $permission->getState(),
					'history' => $permission->getHistory(),
					'username' => $user->getNames().' '.$user->getLastNames(),
					'userIdentification' => $user->getIdentification()
				],
				'datesArray' => $datesArray,
				'datesCompensation' => $datesCompensation
			];
		}
		return new JsonResponse(['status' => true, 'permissions' => $permissionData]);
	}
	//----********************************LICENCIAS****************************************---
	//----------------------------------------------------------------------------------------
	//----------------------------------------------------------------------------------------
	#[Route('contract/create-license', name:'app_contract_create_license')]
	public function createLicense(ManagerRegistry $doctrine, Request $request): JsonResponse
	{
		$isTokenValid = $this->validateTokenSuper($request)->getContent();
		$entityManager = $doctrine->getManager();
		$data = $request->request->all();

		$initialDate = $data['initial_date'] ?? NULL;
		$finalDate = $data['final_date'] ?? NULL;

		if($isTokenValid === false){
			return new JsonResponse(['error' => 'Token no válido']);
		}else{
			$user = $entityManager->getRepository(User::class)->find($data['user']);
			if(!$user){
				throw $this->createNotFoundException('No user found for id' . $data['id']);
			}
			$license = new License();
			$solicitudeDate = new DateTime();
			$license -> setSolicitudeDate($solicitudeDate);

			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$initialDate)){
				$dateTimeInitial = new DateTime($initialDate);
				$license -> setInitialDate($dateTimeInitial);
			}

			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$finalDate)){
				$dateTimeFinal = new DateTime($finalDate);
 				$license -> setFinalDate($dateTimeFinal);
			}

			$license -> setTypeCompensation($data['type_compensation']);
			$license -> setLicense($data['license'] ?? NULL);
			$license -> setReason($data['reason']);
			$license -> setState(0);
			$license -> setUser($user);

			$file = $request->files->get('support_pdf_license');
			if(isset($file)){
				$nameFile = $data['fileName'];
				$identificationUser = $data['identificationUser'];
	
				if($file instanceof UploadedFile){
					$folderDestination = $this->getParameter('contract').'/'.$identificationUser;
					$fileName = $identificationUser.'_'.time().'_'.$nameFile;
					try{
						$file->move($folderDestination,$fileName);
						$license->setSupportPdf($fileName);
					}catch(\Exception $e){
						return new JsonResponse(['error' => 'Error al solicitar la licencia']);
					}
				}
			}else{
				$license->setSupportPdf('Sin soporte');
			}

			date_default_timezone_set('America/Bogota');
			$addToHistory = json_encode(array(array(
				'user' => $user->getId(),
				'responsible' => $user->getSpecialUser(),
				'state' => 0,
				'message' => 'La licencia fue solicitada por '.$user->getNames()." ".$user->getLastNames(),
				'date' => date('Y-m-d H:i:s'),
			)));
			$license->setHistory($addToHistory);

			$entityManager->persist($license);
			$entityManager->flush();

			$immediateBossArray = json_decode($data['arrayImmediateBoss'],true);

			foreach($immediateBossArray as $boss){
				$bossID = $boss['id'];
				$immediateBossUsers = $doctrine->getRepository(User::class)->find($bossID);
				$newNotification = new Notification();
				$newNotification->setSeen(0);
				$newNotification->setUser($immediateBossUsers);
				$newNotification->setMessage('Solicita la aprobación de una licencia');
				$relatedEntity = array(
					'id'=>$license->getId(),
					'applicantId'=>$user->getId(),
					'applicantName'=>$user->getNames()." ".$user->getLastNames(),
					'entity' => 'license'
				);
				$newNotification->setRelatedEntity(json_encode($relatedEntity));
				$entityManager->persist($newNotification);
			}

			$entityManager->flush();
		}
		return new JsonResponse(['status'=>'Success','message'=>'Licencia solicitada con éxito']);
	}
	//-------LISTAR LICENCIA CON EL ID DEL USUARIO
	#[Route('contract/list-licenses/{id}', name:'app_contract_list_licenses')]
	public function listLicense(ManagerRegistry $doctrine, int $id): JsonResponse
	{
		$user = $doctrine->getRepository(User::class)->find($id);
		if(!$user){
			return new JsonResponse(['status' => false, 'message' => 'No se encontró el usuario']);
		}
		$licenses = $doctrine->getRepository(License::class)->findBy(['user'=>$user]);
		if(empty($licenses)){
			return new JsonResponse(['status'=>false,'message'=>'No se encontró ninguna solicitud de licencias']);
		}
		$licensesData = [];
		foreach($licenses as $license){
			$user = $license->getUser();
			$licensesData[] = [
				'license' => [
					'id' => $license->getId(),
					'solicitude_date' => $license->getSolicitudeDate()->format('Y-m-d'),
					'type_compensation' => $license->getTypeCompensation(),
					'license' => $license->getLicense(),
					'reason' => $license->getReason(),
					'initial_date' => $license->getInitialDate()->format('Y-m-d'),
					'final_date' => $license->getFinalDate()->format('Y-m-d'),
					'support_pdf' => $license->getSupportPdf(),
					'state' => $license->getState(),
					'history' => $license->getHistory(),
					'username' => $user->getNames().' '.$user->getLastNames(),
					'userIdentification' => $user->getIdentification()
				]
			];
		}
		return new JsonResponse(['status'=>true, 'license'=>$licensesData]);
	}
	//----------------------------------------------------------------------------------------
	//-------LISTAR LICENCIA CON EL ID DE LA LICENCIA
	#[Route('contract/get-license/{id}', name:'app_contract_get_license')]
	public function getLicense(ManagerRegistry $doctrine, int $id): JsonResponse
	{
		$license = $doctrine->getRepository(License::class)->find($id);

		if (!$license) {
			return new JsonResponse(['status' => false, 'message' => 'No se encontró la licencia']);
		}

		$user = $license->getUser();
		$licenseData = [
				'id' => $license->getId(),
				'solicitude_date' => $license->getSolicitudeDate()->format('Y-m-d'),
				'type_compensation' => $license->getTypeCompensation(),
				'license' => $license->getLicense(),
				'reason' => $license->getReason(),
				'initial_date' => $license->getInitialDate()->format('Y-m-d'),
				'final_date' => $license->getFinalDate()->format('Y-m-d'),
				'support_pdf' => $license->getSupportPdf(),
				'state' => $license->getState(),
				'history' => $license->getHistory(),
				'username' => $user->getNames().' '.$user->getLastNames(),
				'idUser' => $user->getId(),
				'userIdentification' => $user->getIdentification()
			
		];
		return new JsonResponse(['status'=>true, 'license'=>$licenseData]);
	}

	#[Route('contract/delete-license/{id}', name:'app_delete_license')]
	public function deleteLicense(ManagerRegistry $doctrine, Request $request, int $id): JsonResponse
	{
		$token = $request->query->get('token');
		$entityManager = $doctrine->getManager();
		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{
			$license = $entityManager->getRepository(License::class)->find($id);
			if(!$license){
				throw $this->createNotFoundException(
					'No license found for id'.$id['id']
				);	
			}

			$entityManager->remove($license);
			$entityManager->flush();
		}

		return new JsonResponse(['status' => 'Success', 'code' => '200', 'message' => 'Licencia eliminada']);
	}

	#[Route('contract/approve-license', name:'app_approve_license')]
	public function approveLicense(ManagerRegistry $doctrine, ValidateToken $vToken, Request $request): JsonResponse
	{
		$token = $request->query->get('token');
		$licenseId = $request->query->get('licenseId');
		$notificationId = $request->query->get('notificationId');
		$applicant = $request->query->get('applicant');
		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$license = $doctrine->getRepository(License::class)->find($licenseId);
	
		if($license === NULL){
			return new JsonResponse(['message'=>'No existe una licencia'],400,[]);
		}
		$newStateForLicense = 0;
		$newNotification = new Notification();
		$newNotification->setSeen(0);
		$userNames = $doctrine->getRepository(User::class)->find($applicant);
	
		$userNames= $userNames->getNames();
		$relatedEntity = array(
			'id' => $licenseId,
			'applicantId'=>$applicant,
			'applicantName' => $userNames,
			'entity'=>'license'
		);
		$newNotification->setRelatedEntity(json_encode($relatedEntity));
		switch($specialUser){
			case 'CTH':
				$newStateForLicense = 2;
				$userWhoMadeLicense = $license->getUser();
				$newNotification->setUser($userWhoMadeLicense);
				$newNotification->setMessage('Revisión de licencia finalizada.');
				$newNotification->setSeen(1);
				break;
			default:
				$newStateForLicense = 1;
				$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'CTH','userType' => 8]);
				$newNotification->setUser($userForNotification);
				$newNotification->setMessage('solicita la aprobación de una licencia por parte de Coordinación de talento humano');
				break;
			return new JsonResponse(['message'=>'Usuario no autorizado'],403,[]);
		}
		$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
		$notification->setSeen(1);
		$license->setState($newStateForLicense);
		$history = $license->getHistory();
		date_default_timezone_set('America/Bogota');
		$addToHistory = json_encode(array(
			'user' => $user->getId(),
			'responsible' => $user->getSpecialUser(),
			'state' => $newStateForLicense,
			'message' => 'La licencia fue aprobada por '.$user->getNames()." ".$user->getLastNames(),
			'date' => date('Y-m-d H:i:s'),
		));
		$newHistory = rtrim($history, ']').','.$addToHistory.']';
		$license->setHistory($newHistory);
		$entityManager = $doctrine->getManager();
		$entityManager->persist($newNotification);
		$entityManager->flush();
		return new JsonResponse(['message'=> 'Se ha aprobado la licencia con el id'. $licenseId]);
		
	}
	#[Route('contract/reject-license', name:'app_reject_license')]
	public function rejectLicense(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
	{
		$token= $request->query->get('token');
		$licenseId = $request->query->get('licenseId');
		$rejectText = $request->request->get('rejectText');
		$applicant = $request->query->get('applicant');
		$notificationId = $request->query->get('notificationId');

		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$license = $doctrine->getRepository(License::class)->find($licenseId);
		if($license === NULL){
			return new JsonResponse(['message'=>'No existe ninguna licencia solicitada'],400,[]);
		}
		$newNotification = new Notification();
		$newNotification->setSeen(0);
		$userNames = $doctrine->getRepository(User::class)->find($applicant);
	
		$userNames= $userNames->getNames();
		$relatedEntity = array(
			'id' => $licenseId,
			'applicantId' => $applicant,
			'applicantName' => $userNames,
			'entity' => 'license'
		);
		$newNotification->setRelatedEntity(json_encode($relatedEntity));
		switch($specialUser){
			case 'CTH':
				$newNotification->setMessage('Licencia rechazada por Talento humano');
				$userWhoMadeLicense = $license->getUser();
				$newNotification->setUser($userWhoMadeLicense);
				break;
			default:
				$newNotification->setMessage('Licencia rechazada por Jefe inmediato');
				$userWhoMadeLicense = $license->getUser();
				$newNotification->setUser($userWhoMadeLicense);
				break;
		}
		$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
		$notification->setSeen(1);
		$license->setState(3);
		$history = $license->getHistory();
		date_default_timezone_set('America/Bogota');
		$addToHistory = json_encode(array(
			'user' => $user->getId(),
			'responsible' => $user->getSpecialUser(),
			'state' => 3,
			'message' => 'La licencia fue rechazado por'.$user->getNames()." ".$user->getLastNames(),
			'userInput' => $rejectText,
            'date' => date('Y-m-d H:i:s'),
		));
		$newHistory= rtrim($history, ']').','.$addToHistory.']';
		$license->setHistory($newHistory);
		$entityManager = $doctrine->getManager();
		$entityManager->persist($newNotification);
        $entityManager->flush();
        return new JsonResponse(['message' => 'Se ha rechazado la licencia con el id '.$licenseId], 200, []);
	}
	#[Route('contract/all-licenses',name:'app_contract_all_licenses')]
	public function allLicenses(ManagerRegistry $doctrine) : JsonResponse
	{
		$licenseData = [];
		$licenses = $doctrine->getRepository(License::class)->findAll();
		if(empty($licenses)){
			return new JsonResponse(['status'=>false, 'message'=>'No se encontraron licencias solicitados']);
		}
		foreach($licenses as $license){
			$user = $license->getUser();
			$licenseData[] = [
				'license' => [
					'id' => $license->getId(),
					'solicitude_date' => $license->getSolicitudeDate()->format('Y-m-d'),
					'type_compensation' => $license->getTypeCompensation(),
					'license' => $license->getLicense(),
					'reason' => $license->getReason(),
					'initial_date' => $license->getInitialDate()->format('Y-m-d'),
					'final_date' => $license->getFinalDate()->format('Y-m-d'),
					'support_pdf' => $license->getSupportPdf(),
					'state' => $license->getState(),
					'history' => $license->getHistory(),
					'username' => $user->getNames().' '.$user->getLastNames(),
					'userIdentification' => $user->getIdentification()
				]
			];
		}
		return new JsonResponse(['status' => true, 'licenses' => $licenseData]);
	}
	//******************************************INCAPACITY****************************************/
	//--------------------------------------------------------------------------------------------
	//--------------------------------------------------------------------------------------------
	#[Route('/contract/create-incapacity', name:'app_contract_create_incapacity')]
	public function createIncapacity(ManagerRegistry $doctrine, Request $request) : JsonResponse 
	{	
		$isValidToken = $this->validateTokenSuper($request)->getContent();
		$entityManager = $doctrine->getManager();
		$data = $request->request->all();
		
		$incapacityDate = $data['incapacity_date'];

		if($isValidToken === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{
			$user = $entityManager->getRepository(User::class)->find($data['user']);
			$specialUser = $user->getSpecialUser();
			if(!$user){
				throw $this->createNotFoundException('No user found for id'. $data['id']);
			}
			$incapacity = new Incapacity();
			$solicitudeDate = new DateTime();
			$incapacity -> setSolicitudeDate($solicitudeDate);

			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$incapacityDate)){
				$dateIncapacity = new DateTime($incapacityDate);
				$incapacity -> setIncapacityDate($dateIncapacity);
			}
			$incapacity -> setNumberDaysIncapacity($data['number_days_incapacity']);
			$incapacity -> setOriginIncapacity($data['origin_incapacity']);
			$incapacity -> setState(0);
			$incapacity -> setUser($user);

			$file1 = $request->files->get('support_pdf_incapacity');
			$identificationUser = $data['identificationUser'];

			if(isset($file1)){
				$nameFileMedical = $data['fileName1'];	
				if($file1 instanceof UploadedFile){
					$folderDestination = $this->getParameter('contract').'/'.$identificationUser;
					$fileNameMedical = $identificationUser.'_'.time().'_'.$nameFileMedical;
					try{
						$file1->move($folderDestination,$fileNameMedical);
						$incapacity->setSupportPdfIncapacity($fileNameMedical);
					}catch(\Exception $e){
						return new JsonResponse(['error' => 'Error al solicitar una incapacidad']);
					}
				}
			}else{
				$incapacity->setSupportPdfIncapacity('Sin soporte');
			}

			date_default_timezone_set('America/Bogota');
			$addToHistory = json_encode(array(array(
				'user' => $user->getId(),
				'responsible' => $user->getSpecialUser(),
				'state' => 0,
				'message' => 'La incapacidad fue solicitada por '.$user->getNames()." ".$user->getLastNames(),
				'date' => date('Y-m-d H:i:s'),
			)));
			$incapacity->setHistory($addToHistory);

			$entityManager->persist($incapacity);
			$entityManager->flush();

			$newNotification = new Notification();
			$newNotification->setSeen(0);
			$relatedEntity = array(
				'id' => $incapacity->getId(),
				'applicantId'=>$user->getId(),
				'applicantName' => $user->getNames() . " " . $user->getLastNames(),
				'entity' => 'incapacity'    
			);

			if ($specialUser !== 'CTH') {	
				$newNotification->setRelatedEntity(json_encode($relatedEntity));
				$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser' => 'CTH', 'userType' => 8]);
				$newNotification->setUser($userForNotification);
				$newNotification->setMessage('Solicita la aprobación de una incapacidad');
			}
							
			$entityManager->persist($newNotification);

			// $immediateBossArray = json_decode($data['arrayImmediateBoss'],true);
			// // $immediateBossIds = [];

			// foreach ($immediateBossArray as $boss) {
			// 	$bossID = $boss['id'];
			// 	$immediateBossUsers = $doctrine->getRepository(User::class)->find($bossID);
			// 	$newNotification = new Notification();
			// 	$newNotification->setSeen(0);
			// 	$newNotification->setUser($immediateBossUsers);
			// 	$newNotification->setMessage('Solicita la aprobación de una incapacidad');
				
			// 	$relatedEntity = array(
			// 		'id' => $incapacity->getId(),
			// 		'applicantId'=>$user->getId(),
			// 		'applicantName' => $user->getNames() . " " . $user->getLastNames(),
			// 		'entity' => 'incapacity'    
			// 	);
			// 	$newNotification->setRelatedEntity(json_encode($relatedEntity));
				
			// 	$entityManager->persist($newNotification);
			// }
			$entityManager->flush();

		}
		return new JsonResponse(['status'=>'Success','message'=>'Incapacidad solicitada con éxito']);
	}
	//-----------------------------------------------------------------------------------------------
	//---------- LISTAR INCAPACIDAD CON EL ID DEL USUARIO
	#[Route('contract/list-incapacity/{id}', name:'app_contract_list_incapacity')]
	public function listIncapacity(ManagerRegistry $doctrine, int $id): JsonResponse
	{
		$user = $doctrine->getRepository(User::class)->find($id);
		if(!$user){
			return new JsonResponse(['status' => false, 'message' => 'No se encontró el usuario']);
		}
		$incapacitys = $doctrine->getRepository(Incapacity::class)->findBy(['user'=>$user]);
		if(empty($incapacitys)){
			return new JsonResponse(['status'=>false,'message'=>'No se encontró ninguna solicitud de incapacidades']);
		}
		$contracts = $doctrine->getRepository(Contract::class)->findBy(['user'=>$user]);
		if (empty($contracts)) {
            return new JsonResponse(['status' => false, 'message' => 'No se encontraron contratos para este usuario']);
        }
		foreach($contracts as $contract){
			$assignmentContract = $doctrine->getRepository(ContractAssignment::class)->findBy(['contract' => $contract->getId()]);
			$assignmentsCharges = [];
		
			if (!empty($assignmentContract)) {
				foreach ($assignmentContract as $assignment) {
					$charge = $assignment->getCharge();
		
					if ($charge) {
						$assignmentsCharges[] = [
							'nameCharge' => $charge->getName(),
						];
					}
				}
			}
		}

		$incapacityData = [];
		foreach($incapacitys as $incapacity){
			$user = $incapacity->getUser();
			$incapacityData[] = [
					'id' => $incapacity->getId(),
					'solicitude_date' => $incapacity->getSolicitudeDate()->format('Y-m-d'),
					'incapacity_date' => $incapacity->getIncapacityDate()->format('Y-m-d'),
					'number_days_incapacity' => $incapacity->getNumberDaysIncapacity(),
					'origin_incapacity' => $incapacity->getOriginIncapacity(),
					'support_pdf_incapacity' => $incapacity->getSupportPdfIncapacity(),
					'state' => $incapacity->getState(),
					'history' => $incapacity->getHistory(),
					'username' => $user->getNames().' '.$user->getLastNames(),
					'userIdentification' => $user->getIdentification(),
					'emailUser' => $user->getEmail(),
					'phoneUser' => $user->getPhone(),
					'charge'=>$assignmentsCharges
				
			];
		}
		return new JsonResponse(['status'=>true, 'incapacity'=>$incapacityData]);
	}
	//----------------------------------------------------------------------------------------------
	//--------- LISTAR INCAPACIDAD CON EL ID DE LA INCAPACIDAD
	#[Route('contract/get-incapacity/{id}', name:'app_contract_get_incapacity')]
	public function getIncapacity(ManagerRegistry $doctrine, int $id):JsonResponse
	{
		$incapacity = $doctrine->getRepository(Incapacity::class)->find($id);
		if(!$incapacity){
			return new JsonResponse(['status'=>false, 'message'=>'No se encontró la incapacidad']);
		}
		$user = $incapacity->getUser();
		$contracts = $doctrine->getRepository(Contract::class)->findBy(['user'=>$user]);
		if (empty($contracts)) {
            return new JsonResponse(['status' => false, 'message' => 'No se encontraron contratos para este usuario']);
        }
		foreach($contracts as $contract){
			// Obtener todas las asignaciones del contrato actual
			$assignmentContract = $doctrine->getRepository(ContractAssignment::class)->findBy(['contract' => $contract->getId()]);
			$assignmentsCharges = [];
			foreach ($assignmentContract as $assignment) {
				$charge = $assignment->getCharge();

				if ($charge) {
					$assignmentsCharges[] = [
						'nameCharge' => $charge->getName(),
					];
				}
			}
		}

		$incapacityData = [
				'id' => $incapacity->getId(),
				'solicitude_date' => $incapacity->getSolicitudeDate()->format('Y-m-d'),
				'incapacity_date' => $incapacity->getIncapacityDate()->format('Y-m-d'),
				'number_days_incapacity' => $incapacity->getNumberDaysIncapacity(),
				'origin_incapacity' => $incapacity->getOriginIncapacity(),
				'support_pdf_incapacity' => $incapacity->getSupportPdfIncapacity(),
				'state' => $incapacity->getState(),
				'history' => $incapacity->getHistory(),
				'username' => $user->getNames().' '.$user->getLastNames(),
				'userIdentification' => $user->getIdentification(),
				'emailUser' => $user->getEmail(),
				'phoneUser' => $user->getPhone(),
				'charge'=>$assignmentsCharges
		];
		return new JsonResponse(['status'=>true, 'incapacity'=>$incapacityData]);
	}
	#[Route('contract/approve-incapacity', name:'app_approve_incapacity')]
	public function approveIncapacity(ManagerRegistry $doctrine, ValidateToken $vToken, Request $request): JsonResponse
	{
		$token = $request->query->get('token');
		$incapacityId = $request->query->get('incapacityId');
		$notificationId = $request->query->get('notificationId');
		$applicant = $request->query->get('applicant');
		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$incapacity = $doctrine->getRepository(Incapacity::class)->find($incapacityId);

		if($incapacity === NULL){
			return new JsonResponse(['message'=>'No existe una incapacidad'],400,[]);
		}
		$newStateForIncapacity = 0;
		$newNotification = new Notification();
		$newNotification->setSeen(0);
		$userNames = $doctrine->getRepository(User::class)->find($applicant);
	
		$relatedEntity = array(
			'id' => $incapacityId,
			'applicantId'=>$applicant,
			'applicantName' => $userNames->getNames() . " " . $userNames->getLastNames(),
			'entity' => 'incapacity'
		);
		$newNotification->setRelatedEntity(json_encode($relatedEntity));
		switch($specialUser){
			case 'CTH':
				$newStateForIncapacity = 1;
				$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'ASS','userType' => 1]);
                $newNotification->setUser($userForNotification);
                $newNotification->setMessage('solicita la aprobación de una incapacidad por parte de Seguridad y Salud en el trabajo');
				break;
			case 'ASS':
				$newStateForIncapacity = 2;
				$userWhoMadeIncapacity = $incapacity->getUser();
				$newNotification->setUser($userWhoMadeIncapacity);
				$newNotification->setMessage('Revisión de incapacidad finalizada.');
				break;
			default:
				break;

		}
		$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
		$notification->setSeen(1);
		$incapacity->setState($newStateForIncapacity);
		$history = $incapacity->getHistory();
		date_default_timezone_set('America/Bogota');
		$addToHistory = json_encode(array(
			'user' => $user->getId(),
			'responsible' => $user->getSpecialUser(),
			'state' => $newStateForIncapacity,
			'message' => 'La incapacidad fue aprobada por '.$user->getNames()." ".$user->getLastNames(),
			'date' => date('Y-m-d H:i:s'),
		));
		$newHistory = rtrim($history, ']').','.$addToHistory.']';
		$incapacity->setHistory($newHistory);
		$entityManager = $doctrine->getManager();
		$entityManager->persist($newNotification);
		$entityManager->flush();
		return new JsonResponse(['message'=> 'Se ha aprobado la incapacidad con el id'. $incapacityId]);
	}
	#[Route('contract/reject-incapacity', name:'app_reject_incapacity')]
	public function rejectIncapacity(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken):JsonResponse
	{
		$token= $request->query->get('token');
		$incapacityId = $request->query->get('incapacityId');
		$rejectText = $request->request->get('rejectText');
		$applicant = $request->query->get('applicant');
		$notificationId = $request->query->get('notificationId');

		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$incapacity = $doctrine->getRepository(Incapacity::class)->find($incapacityId);
		if($incapacity === NULL){
			return new JsonResponse(['message'=>'No existe ninguna incapacidad solicitada'],400,[]);
		}
		$newNotification = new Notification();
		$newNotification->setSeen(0);
		$userNames = $doctrine->getRepository(User::class)->find($applicant);
	
		$relatedEntity = array(
			'id' => $incapacityId,
			'applicantId' => $applicant,
			'applicantName' => $userNames->getNames() . " " . $userNames->getLastNames(),
			'entity' => 'incapacity'
		);
		$newNotification->setRelatedEntity(json_encode($relatedEntity));
		switch($specialUser){
			case 'CTH':
				$userWhoMadeIncapacity = $incapacity->getUser();
				$newNotification->setUser($userWhoMadeIncapacity);
				$newNotification->setMessage('Incapacidad rechazada por Talento humano');
				break;
			case 'ASS':
				$userWhoMadeIncapacity = $incapacity->getUser();
				$newNotification->setUser($userWhoMadeIncapacity);
                $newNotification->setMessage('Incapacidad rechazada por Asistente seguridad y salud en el trabajo');
				break;

		}
		$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
		$notification->setSeen(1);
		$incapacity->setState(3);
		$history = $incapacity->getHistory();
		date_default_timezone_set('America/Bogota');
		$addToHistory = json_encode(array(
			'user' => $user->getId(),
			'responsible' => $user->getSpecialUser(),
			'state' => 3,
			'message' => 'La incapacidad fue rechazada por '.$user->getNames()." ".$user->getLastNames(),
			'userInput' => $rejectText,
            'date' => date('Y-m-d H:i:s'),
		));
		$newHistory= rtrim($history, ']').','.$addToHistory.']';
		$incapacity->setHistory($newHistory);
		$entityManager = $doctrine->getManager();
		$entityManager->persist($newNotification);
        $entityManager->flush();
        return new JsonResponse(['message' => 'Se ha rechazado la incapacidad con el id '.$incapacityId], 200, []);

	}

	#[Route('contract/all-incapacities', name:'incapacities')]
	public function allIncapacities(ManagerRegistry $doctrine): JsonResponse
	{
		$incapacityData = [];
		$incapacities = $doctrine->getRepository(Incapacity::class)->findAll();
		if (empty($incapacities)) {
			return new JsonResponse(['status'=>false, 'message'=>'No se encontró ninguna solicitud de incapacidades']);
		}

		foreach($incapacities as $incapacity) {
			$user = $incapacity->getUser();
			$assignmentsCharges = [];

			$qb = $doctrine->getRepository(ContractAssignment::class)->createQueryBuilder('ca')
			->join('ca.contract', 'c')
			->where('c.user = :userId') // Suponiendo que los contratos están vinculados a un usuario
			->setParameter('userId', $user->getId())
			->orderBy('c.expirationContract', 'DESC') // Ordenar por fecha de fin descendente (o cualquier otro criterio)
			->setMaxResults(1) // Obtener solo el último
			->getQuery()
			->getOneOrNullResult();
			
			if ($qb && $qb->getCharge()) {
				$charge = $qb->getCharge();
				$assignmentsCharges[] = [
					'nameCharge' => $charge->getName(),
				];
			}

			$incapacityData[] = [
					'id' => $incapacity->getId(),
					'solicitude_date' => $incapacity->getSolicitudeDate()->format('Y-m-d'),
					'incapacity_date' => $incapacity->getIncapacityDate()->format('Y-m-d'),
					'number_days_incapacity' => $incapacity->getNumberDaysIncapacity(),
					'origin_incapacity' => $incapacity->getOriginIncapacity(),
					'support_pdf_incapacity' => $incapacity->getSupportPdfIncapacity(),
					'state' => $incapacity->getState(),
					'history' => $incapacity->getHistory(),
					'username' => $user->getNames().' '.$user->getLastNames(),
					'userIdentification' => $user->getIdentification(),
					'emailUser' => $user->getEmail(),
					'phoneUser' => $user->getPhone(),
					'charge' => $assignmentsCharges,
				
			];
		}
		return new JsonResponse(['status'=>true, 'incapacities'=>$incapacityData]);
	}
	//--****************************************REQUISITON*********************************************----
	///-------------------------------------------------------------------------------------------
	//--------------------------------------------------------------------------------------------
	#[Route('contract/create-requisition', name:'app_contract_create_requisition')]
	public function createRequisition(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
	{
		$token = $request->query->get('token');
		$entityManager = $doctrine->getManager();
		$data = $request->request->all();

		$userLogueado = $vToken->getUserIdFromToken($token);
		$specialUser = $userLogueado->getSpecialUser();

		if($token === false){
			return new JsonResponse(['error' => 'Token no válido']);
		}else{

			// $chargeId = $data['charge'];
			// $charge = $entityManager->getRepository(ContractCharges::class)->find($chargeId);

			$requisition = new Requisition();
			
			$currentDate= new DateTime();
			$requisition->setCurrentdate($currentDate);

			$requisition->setTypeRequisition($data['type_requisition']);
			$requisition->setTypeContract($data['type_contract'] ?? NULL);
			$requisition->setTypeAnotherif($data['type_anotherIf'] ?? NULL);
			$requisition->setNamesCharge($data['names_charge']);
			$requisition->setJustification($data['justification']);
			$requisition->setApprobationDirective($data['approbation_directive']);
			$requisition->setApprobationRector($data['approbation_rector']);
			$requisition->setNumberAct($data['number_act']);
			$requisition->setUser($userLogueado);

			$requisition->setState($specialUser === 'VF' ? 1: 0);

			// $initialDate = $data['initial_date'];
			// $finalDate = $data['final_date'];

			// if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$initialDate)){
			// 	$dateTimeInitial = new DateTime($initialDate);
			// 	$requisition -> setInitialDate($dateTimeInitial);
			// }	

			// if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$finalDate)){
			// 	$dateTimeFinal = new DateTime($finalDate);
 			// 	$requisition -> setFinalDate($dateTimeFinal);
			// }
			
			date_default_timezone_set('America/Bogota');
			$addToHistory = json_encode(array(array(
				'user' => $userLogueado->getId(),
				'responsible' => $userLogueado->getSpecialUser(),
				'state' => $specialUser === 'VF' ? 1 : 0,
				'message' => 'La requisición fue solicitada por '.$userLogueado->getNames()." ".$userLogueado->getLastNames(),
				'date' => date('Y-m-d H:i:s'),
			)));
			$requisition->setHistory($addToHistory);

			$entityManager->persist($requisition);
			$entityManager->flush();

			if (isset($data['user_requisition']) && $data['user_requisition'] !== null) {
				// Obtenemos la requisición y el usuario
				$requisitionId = $requisition->getId();
				$requisitionEntity = $entityManager->getRepository(Requisition::class)->find($requisitionId);
				$dataUserRequisition = $entityManager->getRepository(User::class)->find($data['user_requisition']);
			
				// Creamos el objeto UsersInRequisition y lo configuramos
				$userInRequisition = new UsersInRequisition();
				$userInRequisition->setRequisition($requisitionEntity);
				$userInRequisition->setUser($dataUserRequisition);
				$userInRequisition->setState(2); //ganador revinculación
			
				// Persistimos los datos si todo está bien
				$entityManager->persist($userInRequisition);
				$entityManager->flush();
			}

		}

		return new JsonResponse(['status'=>'Success','message'=>'Requisición creada con éxito', 'idRequisition' => $requisition->getId()]);
	}
	
	// LISTAR REQUISICIÓN CON EL ID DEL USUARIO SOLICITANTE
	#[Route('contract/list-requisition/{id}', name:'app_contract_list_requisition')]
	public function listRequisition(ManagerRegistry $doctrine, int $id): JsonResponse
	{
		$user = $doctrine->getRepository(User::class)->find($id);
		if (!$user) {
            return new JsonResponse(['status' => false, 'message' => 'No se encontró el usuario']);
        }
		$requisitions = $doctrine->getRepository(Requisition::class)->findBy(['user'=>$user]);
		if(empty($requisitions)){
			return new JsonResponse(['status'=>false,'message'=>'No se encontró una solicitud de requisición solicitada.']);
		}

		$requisitionData = [];
		foreach($requisitions as $requisition){
			//$requisitionUser = [];
			// $userInRequisitions = $doctrine->getRepository(UsersInRequisition::class)->findBy(['requisition'=>$requisition->getId()]);
			// foreach($userInRequisitions as $userInRequisition){
			// 	$userName = $userInRequisition->getUser();
			// 	if($userName){
			// 		$requisitionUser[] = [
			// 			'names' => $userName->getNames(),
			// 			'lastNames' => $userName->getLastNames()
			// 		];
			// 	}
			// }

			//---------------------------------------------------------------------------------
			//----------------------------- CAMBIOS DE REQUISICIÓN ----------------------------
			//$charge = $requisition->getCharge();
			$user = $requisition->getUser();

			$requisitionData[] = [
				'requisition'=>[
					'id' => $requisition->getId(),
					'currentDate' => $requisition->getCurrentdate() ? $requisition->getCurrentdate()->format('Y-m-d') : NULL,
					'type_requisition' => $requisition->getTypeRequisition(),
					'type_contract' => $requisition->getTypeContract(),
					'type_anotherIF' => $requisition->getTypeAnotherif(),
					'names_charge' => $requisition->getNamesCharge(),
					'justification' => $requisition->getJustification(),
					// 'work_dedication' => $requisition->getWorkDedication(),
					// 'hours' => $requisition->getHours(),
					// 'initial_date' => $requisition->getInitialDate()->format('Y-m-d'),
					// 'final_date' => $requisition->getFinalDate()->format('Y-m-d'),
					// 'duration' => $requisition->getDurationContract(),
					// 'specific_functions' => $requisition->getSpecificFunctions(),
					// 'salary' => $requisition->getSalary(),
					'approbation_directive' => $requisition->getApprobationDirective(),
					'approbation_rector' => $requisition->getApprobationRector(),
					'number_act' => $requisition->getNumberAct(),
					'state' => $requisition->getState(),
					'history' => $requisition->getHistory(),
					//'chargeName' => $charge->getName(),
					'username' => $user->getNames().' '.$user->getLastNames(),
					'userIdentification' => $user->getIdentification(),
					'idUserRequisition' => $user->getId()
				],
				//'requisitionUser' => $requisitionUser
			];
		}

		return new JsonResponse(['status' => true, 'requisition_data' => $requisitionData]);
	}
	
	// Listar requisición con el id de la requisición
	#[Route('contract/get-requisition/{id}', name:'app_contract_get_requisition')]
	public function getRequisition(ManagerRegistry $doctrine, int $id): JsonResponse
	{
		$requisition = $doctrine->getRepository(Requisition::class)->find($id);

		if (!$requisition) {
			return new JsonResponse(['status' => false, 'message' => 'No se encontró la requisición']);
		}

		//$userInRequisitions = $doctrine->getRepository(UsersInRequisition::class)->findBy(['requisition' => $requisition]);

		//$requisitionUser = [];

		// foreach ($userInRequisitions as $userInRequisition) {
		// 	$userName = $userInRequisition->getUser();
		// 	if ($userName) {
		// 		$requisitionUser[] = [
		// 			'names' => $userName->getNames(),
		// 			'lastNames' => $userName->getLastNames()
		// 		];
		// 	}
		// }

		//$charge = $requisition->getCharge();
		$user = $requisition->getUser();

		$requisitionData = [
			'requisition' => [
				'id' => $requisition->getId(),
				'currentDate' => $requisition->getCurrentdate() ? $requisition->getCurrentdate()->format('Y-m-d') : NULL,
				'type_requisition' => $requisition->getTypeRequisition(),
				'type_contract' => $requisition->getTypeContract(),
				'type_anotherIF' => $requisition->getTypeAnotherif(),
				'names_charge' => $requisition->getNamesCharge(),
				'justification' => $requisition->getJustification(),
				// 'work_dedication' => $requisition->getWorkDedication(),
				// 'hours' => $requisition->getHours(),
				// 'initial_date' => $requisition->getInitialDate()->format('Y-m-d'),
				// 'final_date' => $requisition->getFinalDate()->format('Y-m-d'),
				// 'duration' => $requisition->getDurationContract(),
				// 'specific_functions' => $requisition->getSpecificFunctions(),
				// 'salary' => $requisition->getSalary(),
				'approbation_directive' => $requisition->getApprobationDirective(),
				'approbation_rector' => $requisition->getApprobationRector(),
				'number_act' => $requisition->getNumberAct(),
				'state' => $requisition->getState(),
				'history' => $requisition->getHistory(),
				//'chargeName' => $charge->getName(),
				'username' => $user->getNames().' '.$user->getLastNames(),
				'userIdentification' => $user->getIdentification(),
				'idUserRequisition' => $user->getId()
			],
			//'requisitionUser' => $requisitionUser
		];

    	return new JsonResponse(['status' => true, 'requisition_data' => $requisitionData]);
	}

	#[Route('contract/approve-requisition', name:'app_approve_requisition')]
	public function approveRequisition(ManagerRegistry $doctrine, ValidateToken $vToken, Request $request) : JsonResponse
	{
		$token = $request->query->get('token');
		$requisitionId = $request->query->get('requisitionId');
		$notificationId = $request->query->get('notificationId');
		$applicantId = $request->query->get('applicant');

		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$requisition = $doctrine->getRepository(Requisition::class)->find($requisitionId);
		if($requisition === NULL){
			return new JsonResponse(['message'=>'No existe una requisición'],400,[]);
		}
		$newStateForRequisition = 0;
		$newNotification = new Notification();
		$newNotification->setSeen(0);
		$userNames = $doctrine->getRepository(User::class)->find($applicantId);
		$userNames = $userNames->getNames()." ".$userNames->getLastNames();

		$relatedEntity = array(
			'id'=>$requisitionId,
			'applicantId'=>$applicantId,
            'applicantName'=>$userNames,
			'entity'=>'requisition'
		);
		$newNotification->setRelatedEntity(json_encode($relatedEntity));
		switch($specialUser){
			case 'VF':
				$newStateForRequisition = 1;
				$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'CTH','userType' => 8]);
                $newNotification->setUser($userForNotification);
                $newNotification->setMessage('Envia la aprobación de la requisición solicitada');
				break;
			case 'CTH':
				$userWhoMadeRequisition = $requisition->getUser();
				$newNotification->setUser($userWhoMadeRequisition);
				$newNotification->setMessage('Revisión de requisición finalizada.');
				break;
			// case 'REC':
			// 	$newStateForRequisition = 3;
			// 	$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'CTH','userType' => 8]);
            //     $newNotification->setUser($userForNotification);
            //     $newNotification->setMessage('Finalización de requisición exitosa.');
			// 	break;

			// default:
			// 	$newStateForRequisition = 1;
			// 	$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'VF', 'userType'=>1]);
			// 	$newNotification->setUser($userForNotification);
			// 	$newNotification->setMessage('solicita la aprobación de una requisición por parte de Vicerrectoría Financiera');
			// 	break;
		}
		$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
		$notification->setSeen(1);
		$requisition->setState($newStateForRequisition);
		$history = $requisition->getHistory();
		date_default_timezone_set('America/Bogota');
		$addToHistory = json_encode(array(
			'user' => $user->getId(),
			'responsible' => $user->getSpecialUser(),
			'state' => $newStateForRequisition,
			'message' => 'La requisición fue aprobada por '.$user->getNames()." ".$user->getLastNames(),
			'date' => date('Y-m-d H:i:s'),
		));
		$newHistory = rtrim($history, ']').','.$addToHistory.']';
		$requisition->setHistory($newHistory);
		$entityManager = $doctrine->getManager();
		$entityManager->persist($newNotification);
		$entityManager->flush();
		return new JsonResponse(['message'=> 'Se ha aprobado la requisición con el id'. $requisitionId]);
		
	}

	#[Route('contract/reject-requisition', name:'app_reject_requisition')]
	public function rejectRequisition(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
	{
		$token = $request->query->get('token');
		$requisitionId= $request->query->get('requisitionId');
		$rejectText = $request->request->get('rejectText');
		$applicantId = $request->query->get('applicant');
		$notificationId = $request->query->get('notificationId');

		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$requisition = $doctrine->getRepository(Requisition::class)->find($requisitionId);
		if($requisition === NULL){
			return new JsonResponse(['message' => 'No existe ninguna requisición solicitada'], 400, []);
		}
		$newNotification = new Notification();
		$newNotification->setSeen(0);
		$userNames = $doctrine->getRepository(User::class)->find($applicantId);
		$userNames = $userNames->getNames()." ".$userNames->getLastNames();

		$relatedEntity = array(
			'id' => $requisitionId,
			'applicantId'=>$applicantId,
            'applicantName'=>$userNames,
			'entity' => 'requisition'
		);
		$newNotification->setRelatedEntity(json_encode($relatedEntity));
		switch($specialUser){
			case 'VF':
                $newNotification->setMessage('Requisición rechazada por Vicerrectoria financiera');
				$userWhoMadeLicense = $requisition->getUser();
				$newNotification->setUser($userWhoMadeLicense);
				break;
			// case 'REC':
            //     $newNotification->setMessage('Requisición rechazada por Rectoría');
			// 	$userWhoMadeLicense = $requisition->getUser();
			// 	$newNotification->setUser($userWhoMadeLicense);
			// 	break;
			// case 'CTH':
            //     $newNotification->setMessage('Requisición rechazada por Talento humano');
			// 	$userWhoMadeLicense = $requisition->getUser();
			// 	$newNotification->setUser($userWhoMadeLicense);
			// 	break;
			// default:
			// 	$newNotification->setMessage('Requisición rechazada por Jefe inmediato');
			// 	$userWhoMadeRequisition = $requisition->getUser();
			// 	$newNotification->setUser($userWhoMadeRequisition);
			// 	break;
		}
		$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
		$notification->setSeen(1);

		$requisition->setState(2); //Rechazada por VF
		$history = $requisition->getHistory();
		date_default_timezone_set('America/Bogota');
		$addToHistory = json_encode(array(
			'user' => $user->getId(),
			'responsible' => $user->getSpecialUser(),
			'state' => 2,
			'message' => 'La requisición fue rechazada por'.$user->getNames()." ".$user->getLastNames(),
			'userInput' => $rejectText,
            'date' => date('Y-m-d H:i:s'),
		));
		$newHistory= rtrim($history, ']').','.$addToHistory.']';
		$requisition->setHistory($newHistory);
		$entityManager = $doctrine->getManager();
		$entityManager->persist($newNotification);
        $entityManager->flush();
        return new JsonResponse(['message' => 'Se ha rechazado la requisición con el id '.$requisitionId], 200, []);
	}

	#[Route('contract/all-requisitions', name: 'app_contract_all_requisitions')]
	public function allRequisitions(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
	{
		$token = $request->query->get('token');
		$requisitionData = [];
		
		$userLogueado = $vToken->getUserIdFromToken($token);
		
		if($userLogueado === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		} else {
			// Obtén el repositorio de la entidad Requisition
			$requisitionRepository = $doctrine->getRepository(Requisition::class);
			
			// Filtra las requisiciones del usuario logueado
			$requisitions = $requisitionRepository->findBy(['user' => $userLogueado]);
			
			if (empty($requisitions)) {
				return new JsonResponse(['status' => false, 'message' => 'No se encontraron requisiciones.']);
			}
	
			foreach ($requisitions as $requisition) {
				$user = $requisition->getUser();
	
				$requisitionData[] = [
					'id' => $requisition->getId(),
					'currentDate' => $requisition->getCurrentdate() ? $requisition->getCurrentdate()->format('Y-m-d') : NULL,
					'type_requisition' => $requisition->getTypeRequisition(),
					'type_contract' => $requisition->getTypeContract(),
					'type_anotherIF' => $requisition->getTypeAnotherif(),
					'names_charge' => $requisition->getNamesCharge(),
					'justification' => $requisition->getJustification(),
					'approbation_directive' => $requisition->getApprobationDirective(),
					'approbation_rector' => $requisition->getApprobationRector(),
					'number_act' => $requisition->getNumberAct(),
					'state' => $requisition->getState(),
					'history' => $requisition->getHistory(),
					'username' => $user->getNames().' '.$user->getLastNames(),
					'userIdentification' => $user->getIdentification()
				];
			}
		}
		return new JsonResponse(['status' => true, 'requisition_data' => $requisitionData]);
	}
	
	#[Route('contract/all-user-in-requisition', name:'app_contract_all_user_in_requisition')]
	public function allUserInRequisition(ManagerRegistry $doctrine, Request $request): JsonResponse
	{
		$token = $request->query->get('token');
		$UserInRequisitions = $doctrine->getRepository(UsersInRequisition::class)->findAll();
		$entityManager = $doctrine->getManager();
	
		if($token === false){
			return new JsonResponse(['ERROR'=>'Token no válido']);
		}else{
			if (empty($UserInRequisitions)) {
				return new JsonResponse(['status' => false, 'message' => 'No se encontraron usuarios en requisiciones.']);
			}
	
			$requisitionUser = [];
			foreach ($UserInRequisitions as $userInRequisition) {
				$user = $userInRequisition->getUser();
				$requisition = $userInRequisition->getRequisition();
				$state = $userInRequisition->getState();
	
				$existingDirectContract = $entityManager->getRepository(DirectContract::class)->findOneBy([
					'requisition' => $requisition,
					'state' => 1
				]);

				if ($user) {
					$userData = [
						'user' => $user->getNames().' '.$user->getLastNames(),
						'userId' => $user->getId(),
						'email' => $user->getEmail(),
						'phone' => $user->getPhone(),
						'typeIdentification' => $user->getTypeIdentification(),
						'identification' => $user->getIdentification(),
						'stateUsersInRequisition' => $state,
					];
	
					if ($existingDirectContract) {
						$userData = array_merge($userData, [
							'id' => $existingDirectContract->getId(),
							'work_dedication' => $existingDirectContract->getWorkDedication(),
							'hours' => $existingDirectContract->getHours(),
							'initial_date' => $existingDirectContract->getInitialDate()->format('Y-m-d'),
							'final_date' => $existingDirectContract->getFinalDate()->format('Y-m-d'),
							'duration' => $existingDirectContract->getDurationContract(),
							'specific_functions' => $existingDirectContract->getSpecificFunctions(),
							'salary' => $existingDirectContract->getSalary(),
							'solicitude_date' => $existingDirectContract->getSolicitudeDate()->format('Y-m-d'),
							'state' => $existingDirectContract->getState(),
							'history' => json_decode($existingDirectContract->getHistory(), true),
							'chargeId' => $existingDirectContract->getCharge()->getId(),
							'chargeName' => $existingDirectContract->getCharge()->getName(),
							'typeEmployee' => $existingDirectContract->getCharge()->getTypeEmployee(),
							'profileId' => $existingDirectContract->getProfile()->getId(),
							'profileName' => $existingDirectContract->getProfile()->getName(),
							'type_requisition' => $requisition->getTypeRequisition(),
							'type_contract' => $requisition->getTypeContract(),
							'type_anotherIF' => $requisition->getTypeAnotherif(),
							'names_charge' => $requisition->getNamesCharge(),
							'justification' => $requisition->getJustification(),
						]);
					}
	
					$requisitionUser[] = $userData;
				}
			}
	
			return new JsonResponse(['status' => true, 'requisition_data' => $requisitionUser]);
		}
	}

	#[Route('contract/list-user-in-requisition/{id}', name:'app_contract_list_user_in_requisition')]
	public function listUserInRequisition(ManagerRegistry $doctrine, Request $request, int $id): JsonResponse
	{
		$token = $request->query->get('token');
		$user = $doctrine->getRepository(User::class)->find($id);
		$entityManager = $doctrine->getManager();

		if (!$token) {
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}

		if (!$user) {
			return new JsonResponse(['status' => false, 'message' => 'No se encontró el usuario']);
		}

		// Buscar la última requisición del usuario
		$userInRequisition = $doctrine->getRepository(UsersInRequisition::class)->findOneBy(
			['user' => $user],
			['id' => 'DESC'] // Ordenar por ID en orden descendente para obtener el último registro
		);

		if (!$userInRequisition) {
			return new JsonResponse(['status' => false, 'message' => 'No se encontró usuarios en requisiciones']);
		}

		$requisition = $userInRequisition->getRequisition();
		$state = $userInRequisition->getState();

		// Buscar contrato directo relacionado con esta requisición
		$existingDirectContract = $entityManager->getRepository(DirectContract::class)->findOneBy([
			'requisition' => $requisition,
		]);

		$requisitionUser = [
			'user' => $user->getNames() . ' ' . $user->getLastNames(),
			'userId' => $user->getId(),
			'email' => $user->getEmail(),
			'phone' => $user->getPhone(),
			'typeIdentification' => $user->getTypeIdentification(),
			'identification' => $user->getIdentification(),
			'stateUsersInRequisition' => $state,
		];

		// Si hay un contrato directo, añadir sus datos
		if ($existingDirectContract) {
			$requisitionUser = array_merge($requisitionUser, [
				'id' => $existingDirectContract->getId(),
				'work_dedication' => $existingDirectContract->getWorkDedication(),
				'hours' => $existingDirectContract->getHours(),
				'initial_date' => $existingDirectContract->getInitialDate()->format('Y-m-d'),
				'final_date' => $existingDirectContract->getFinalDate()->format('Y-m-d'),
				'duration' => $existingDirectContract->getDurationContract(),
				'specific_functions' => $existingDirectContract->getSpecificFunctions(),
				'salary' => $existingDirectContract->getSalary(),
				'solicitude_date' => $existingDirectContract->getSolicitudeDate()->format('Y-m-d'),
				'state' => $existingDirectContract->getState(),
				'history' => json_decode($existingDirectContract->getHistory(), true),
				'chargeId' => $existingDirectContract->getCharge()->getId(),
				'chargeName' => $existingDirectContract->getCharge()->getName(),
				'typeEmployee' => $existingDirectContract->getCharge()->getTypeEmployee(),
				'profileId' => $existingDirectContract->getProfile()->getId(),
				'profileName' => $existingDirectContract->getProfile()->getName(),
			]);
		}

		// Añadir datos de la requisición
		$requisitionUser = array_merge($requisitionUser, [
			'type_requisition' => $requisition->getTypeRequisition(),
			'type_contract' => $requisition->getTypeContract(),
			'type_anotherIF' => $requisition->getTypeAnotherif(),
			'names_charge' => $requisition->getNamesCharge(),
			'justification' => $requisition->getJustification(),
		]);

		return new JsonResponse(['status' => true, 'requisition_data' => $requisitionUser]);
	}

	
	//-------------------------------------------------------------------------------------------
	//-----------------------------Reemployment-------------------------------------------------
	#[Route('/contract/create-reemployment', name:'app_contract_create_reemployment')]
	public function createReemploymen(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
	{
		$token= $request->query->get('token');
		$entityManager = $doctrine->getManager();
		$data = $request->request->all();

		$userLogueado = $vToken->getUserIdFromToken($token);
		$specialUser = $userLogueado->getSpecialUser();

		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{
			$user = $entityManager->getRepository(User::class)->find($data['user']);
			if(!$user){
				throw $this->createNotFoundException('No user found for id' . $data['id']);
			}
			$chargeId = $entityManager->getRepository(ContractCharges::class)->find($data['chargeId']);
			if(!$chargeId){
				throw $this->createNotFoundException('No charge found for id' . $data['id']);
			}
			$profileId = $entityManager->getRepository(Profile::class)->find($data['profileId']);
			if(!$profileId){
				throw $this->createNotFoundException('No profile found for id' . $data['id']);
			}

			$initialDate = $data['initial_date'];
			$finalDate = $data['final_date'];
	
			$reemployment = new Reemployment();
			$solicitudeDate = new DateTime();
			$reemployment -> setSolicitudeDate($solicitudeDate);

			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$initialDate)){
				$dateTimeInitial = new DateTime($initialDate);
				$reemployment -> setInitialDate($dateTimeInitial);
			}	

			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$finalDate)){
				$dateTimeFinal = new DateTime($finalDate);
 				$reemployment -> setFinalDate($dateTimeFinal);
			}

			$reemployment -> setWorkDedication($data['workDedication']);
			$reemployment -> setSalary($data['salary']);
			$reemployment -> setHours($data['hours']);
			$reemployment -> setState(0);
			$reemployment -> setStateUser(3);
			$reemployment -> setStateContract(0);

			$currentYear = date('Y');
			$currentMonth = date('m');

			if ($currentMonth >= '1' && $currentMonth <= '6') {
				
				$reemployment->setPeriod('A' . $currentYear);
			} elseif ($currentMonth >= '7' && $currentMonth <= '12') {
				$reemployment->setPeriod('B' . $currentYear);
			}

			//$reemployment -> setPeriod('A2024');
			$reemployment -> setCharges($chargeId);
			$reemployment -> setProfile($profileId);
			$reemployment -> setUser($user);

			date_default_timezone_set('America/Bogota');
			$addToHistory = json_encode(array(array(
				'user' => $userLogueado->getId(),
				'responsible' => $userLogueado->getSpecialUser(),
				'state' => $specialUser === 'VF' ? 1 : 0,
				'message' => 'La solicitud de revinculación del personal fue solicitado por '.$userLogueado->getNames()." ".$userLogueado->getLastNames(),
				'date' => date('Y-m-d H:i:s'),
			)));
			$reemployment->setHistory($addToHistory);

			$entityManager->persist($reemployment);
			$entityManager->flush();
			
			return new JsonResponse(['message'=>'Revinculación solicitada con exito.'],200,[]);

		}
	}

	#[Route('/contract/update-reemployment', name:'app_contract_reemployment_update')]
	public function updateReemployment(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken) : JsonResponse
	{
		$token = $request->query->get('token');
		$entityManager = $doctrine->getManager();
        $data = $request->request->all();
		$userLogueado = $vToken->getUserIdFromToken($token);
		$specialUser = $userLogueado->getSpecialUser();

		$reemployment = $entityManager->getRepository(Reemployment::class)->find($data['id']);

		if(!$reemployment){
			throw $this->createNotFoundException(
				'No reemployment found for id'.$data['id']
			);
		}

		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{
			$user = $entityManager->getRepository(User::class)->find($data['user']);
			if(!$user){
				throw $this->createNotFoundException('No user found for id' . $data['id']);
			}
			$chargeId = $entityManager->getRepository(ContractCharges::class)->find($data['chargeId']);
			if(!$chargeId){
				throw $this->createNotFoundException('No level found for id' . $data['id']);
			}
			$profileId = $entityManager->getRepository(Profile::class)->find($data['profileId']);
			if(!$profileId){
				throw $this->createNotFoundException('No profile found for id' . $data['id']);
			}

			$initialDate = $data['initial_date'];
			$finalDate = $data['final_date'];

			$solicitudeDate = new DateTime();
			$reemployment -> setSolicitudeDate($solicitudeDate);

			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$initialDate)){
				$dateTimeInitial = new DateTime($initialDate);
				$reemployment -> setInitialDate($dateTimeInitial);
			}	

			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$finalDate)){
				$dateTimeFinal = new DateTime($finalDate);
 				$reemployment -> setFinalDate($dateTimeFinal);
			}

			$reemployment -> setWorkDedication($data['workDedication']);
			$reemployment -> setSalary($data['salary']);
			$reemployment -> setHours($data['hours']);
			$reemployment -> setState(0);
			$reemployment -> setStateUser(3);
			$reemployment -> setStateContract(0);
			$reemployment -> setPeriod('A2024');
			$reemployment -> setCharges($chargeId);
			$reemployment -> setProfile($profileId);
			$reemployment -> setUser($user);

			date_default_timezone_set('America/Bogota');
			$addToHistory = json_encode(array(array(
				'user' => $userLogueado->getId(),
				'responsible' => $userLogueado->getSpecialUser(),
				'state' =>  $specialUser === 'VF' ? 1 : 0,
				'message' => 'Actualización de revinculación del personal fue solicitado por '.$userLogueado->getNames()." ".$userLogueado->getLastNames(),
				'date' => date('Y-m-d H:i:s'),
			)));
			$reemployment->setHistory($addToHistory);

			$entityManager->persist($reemployment);
			$entityManager->flush();
			
			return new JsonResponse(['message'=>'Actualización de revinculación exitosa.'],200,[]);

		}
	}
	#[Route('/contract/delete-reemployment/{id}', name:'app_contract_reemployment_delete')]
	public function deleteReemployment(ManagerRegistry $doctrine,Request $request, int $id): JsonResponse
	{
		$token = $request->query->get('token');
		$entityManager = $doctrine->getManager();
		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{
			$reemployment = $entityManager->getRepository(Reemployment::class)->find($id);

			if(!$reemployment){
				throw $this->createNotFoundException(
					'No reemployment found for id'.$id['id']
				);	
			}

			$entityManager->remove($reemployment);
			$entityManager->flush();
		}

		return new JsonResponse(['status' => 'Success', 'code' => '200', 'message' => 'Usuario revinculado eliminado']);
	}
	#[Route('/contract/list-reemployment', name:'app_contract_reemployment_list')]
	public function listReemployment(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken ) : JsonResponse
	{
		$token = $request->query->get('token');
		$typeReemployment = $request->query->get('typeReemployment');

		$userLogueado = $vToken->getUserIdFromToken($token);
		$specialUser = $userLogueado->getSpecialUser();

		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{

		$queryUser = $doctrine->getManager()->createQueryBuilder();
		$queryUser
			->select('r')
			->from(Reemployment::class, 'r')
			->leftJoin('r.charges', 'cc') 
			->where('r.finalDate >= :expirationPeriod')
			->setParameters([
				'expirationPeriod' => date('Y-m-d')
			]);

		$reemploymentsUsers = $queryUser->getQuery()->getResult();

		if (empty($reemploymentsUsers)) {
			return new JsonResponse(['status' => false, 'message' => 'No se encontró una lista de revinculación']);
		}

		foreach($reemploymentsUsers as $reemployment){
			$user = $reemployment->getUser();
			$workDedication = $reemployment->getWorkDedication();

			$response[] = [
				'id' => $reemployment->getId(),
				'period' => $reemployment->getPeriod(),
				'solicitude_date' => $reemployment->getSolicitudeDate()->format('Y-m-d'),
				'initial_date' => $reemployment->getInitialDate()->format('Y-m-d'),
				'final_date' => $reemployment->getFinalDate()->format('Y-m-d'),
				'hours' => $reemployment->getHours(),
				'salary' => $reemployment->getSalary(),
				'state' => $reemployment->getState(),
				'stateUser' => $reemployment->getStateUser(),
				'stateContract' => $reemployment->getStateContract(),
				'chargeId' => $reemployment->getCharges()->getId(),
				'chargeName' => $reemployment->getCharges()->getName(),
				'chargeWorkDedication' => $workDedication,
				'chargeSalary' => $reemployment->getCharges()->getSalary(),
				'typeEmployee' => $reemployment->getCharges()->getTypeEmployee(),
				'profileId' => $reemployment->getProfile()->getId(),
				'profileName' => $reemployment->getProfile()->getName(),
				'user' => $user->getNames().' '.$user->getLastNames(),
				'userId' => $user->getId(),
				'specialUser' => $user->getSpecialUser(),
				'identification' => $user->getIdentification(),
				'email' => $user->getEmail(),
				'phone' => $user->getPhone(),
				'history' => json_decode($reemployment->getHistory(), true)
			];
		}
		$filtered =  array_filter($response, function($var) use($typeReemployment){
			switch($typeReemployment){
				case 'VF':
					return $var['typeEmployee'] === 'AD';
				case 'DIRENF':
					return $var['typeEmployee'] === 'PR' && $var['history'][0]['responsible'] === 'DIRENF';
				case 'DIRASS':
					return $var['typeEmployee'] === 'PR' && $var['history'][0]['responsible'] === 'DIRASS';
				case 'VAE':
					return $var['typeEmployee'] === 'PR' && $var['history'][0]['responsible'] === 'VAE';
				case 'CTH':
					return $var['state'] === 1;
			}
		});
	}
		return new JsonResponse(['status' => true, 'reemployment' => array_values($filtered)]);
	}

	//LISTA SIN FILTROS DE LA ENTIDAD REEMPLOYMENT.
	#[Route('/contract/allReemployments', name:'app_contract_all_reemployments')]
	public function listAllReemploymenst(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
	{
		$token = $request->query->get('token');
		$userLogueado = $vToken->getUserIdFromToken($token);
		$specialUser = $userLogueado->getSpecialUser();

		$data =$request->request->all();

		$isAll = filter_var($data['isAll'], FILTER_VALIDATE_BOOLEAN);

		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{

			if($isAll){
				$reemploymentsUsers = $doctrine->getRepository(Reemployment::class)->findAll();
			}else{
				$queryUser = $doctrine->getManager()->createQueryBuilder();
				$queryUser
					->select('r')
					->from('App\Entity\Reemployment', 'r')
					->leftJoin('r.charges', 'cc') 
					->where('r.finalDate >= :expirationPeriod')
					->setParameters([
						'expirationPeriod' => date('Y-m-d')
					]);
	
				$reemploymentsUsers = $queryUser->getQuery()->getResult();
			}

			if(empty($reemploymentsUsers)){
				return new JsonResponse(['status'=>false, 'message'=>'No existen registros de revinculación']);
			}
			foreach($reemploymentsUsers as $reemployment){
				$user = $reemployment->getUser();
				$workDedication = $reemployment->getWorkDedication();

				$reemploymentData[] = [
					'id' => $reemployment->getId(),
					'period' => $reemployment->getPeriod(),
					'solicitude_date' => $reemployment->getSolicitudeDate()->format('Y-m-d'),
					'initial_date' => $reemployment->getInitialDate()->format('Y-m-d'),
					'final_date' => $reemployment->getFinalDate()->format('Y-m-d'),
					'hours' => $reemployment->getHours(),
					'salary' => $reemployment->getSalary(),
					'state' => $reemployment->getState(),
					'stateUser' => $reemployment->getStateUser(),
					'stateContract' => $reemployment->getStateContract(),
					'chargeId' => $reemployment->getCharges()->getId(),
					'chargeName' => $reemployment->getCharges()->getName(),
					'chargeWorkDedication' => $workDedication,
					'chargeSalary' => $reemployment->getCharges()->getSalary(),
					'typeEmployee' => $reemployment->getCharges()->getTypeEmployee(),
					'profileId' => $reemployment->getProfile()->getId(),	
					'profileName' => $reemployment->getProfile()->getName(),
					'user' => $user->getNames().' '.$user->getLastNames(),
					'userId' => $user->getId(),
					'specialUser' => $user->getSpecialUser(),
					'identification' => $user->getIdentification(),
					'email' => $user->getEmail(),
					'phone' => $user->getPhone(),
					'history' => json_decode($reemployment->getHistory(), true)
	
				];
			}
		}
		return new JsonResponse(['status'=>true, 'allReemployments' => $reemploymentData]);
	}
	//---------------------------------------------------------------------------------------------
	//------------ LISTAR REVINCULACIONES DE TODOS LOS PERIODOS
	#[Route('/contract/list-reemployment-period', name:'app_contract_reemployment_list_period')]
	public function listReemploymentPeriod(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken ) : JsonResponse
	{
		$token = $request->query->get('token');
		$typeReemployment = $request->query->get('typeReemployment');
		$periodSelected = $request->query->get('periodSelected');

		$userLogueado = $vToken->getUserIdFromToken($token);
		$specialUser = $userLogueado->getSpecialUser();

		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{

			if($periodSelected != null){
			$queryUser = $doctrine->getManager()->createQueryBuilder();
			$queryUser
				->select('r')
				->from(Reemployment::class, 'r')
				->where('r.period = :periodSelected')
			    ->setParameter('periodSelected', $periodSelected);
			}
		}

		$reemploymentsUsers = $queryUser->getQuery()->getResult();

		if (empty($reemploymentsUsers)) {
			return new JsonResponse(['status' => false, 'message' => 'No se encontró una lista de revinculación']);
		}

		foreach($reemploymentsUsers as $reemployment){
			$user = $reemployment->getUser();
			$workDedication = $reemployment->getWorkDedication();

			$response[] = [
				'id' => $reemployment->getId(),
				'period' => $reemployment->getPeriod(),
				'solicitude_date' => $reemployment->getSolicitudeDate()->format('Y-m-d'),
				'initial_date' => $reemployment->getInitialDate()->format('Y-m-d'),
				'final_date' => $reemployment->getFinalDate()->format('Y-m-d'),
				'hours' => $reemployment->getHours(),
				'salary' => $reemployment->getSalary(),
				'state' => $reemployment->getState(),
				'stateUser' => $reemployment->getStateUser(),
				'stateContract' => $reemployment->getStateContract(),
				'chargeId' => $reemployment->getCharges()->getId(),
				'chargeName' => $reemployment->getCharges()->getName(),
				'chargeWorkDedication' => $workDedication,
				'chargeSalary' => $reemployment->getCharges()->getSalary(),
				'typeEmployee' => $reemployment->getCharges()->getTypeEmployee(),
				'profileId' => $reemployment->getProfile()->getId(),
				'profileName' => $reemployment->getProfile()->getName(),
				'user' => $user->getNames().' '.$user->getLastNames(),
				'userId' => $user->getId(),
				'specialUser' => $user->getSpecialUser(),
				'identification' => $user->getIdentification(),
				'email' => $user->getEmail(),
				'phone' => $user->getPhone(),
				'history' => json_decode($reemployment->getHistory(), true)
			];
		}
		$filtered =  array_filter($response, function($var) use($typeReemployment){
			switch($typeReemployment){
				case 'VF':
					return $var['typeEmployee'] === 'AD';
				case 'DIRENF':
					return $var['typeEmployee'] === 'PR' && $var['history'][0]['responsible'] === 'DIRENF';
				case 'DIRASS':
					return $var['typeEmployee'] === 'PR' && $var['history'][0]['responsible'] === 'DIRASS';
				case 'VAE':
					return $var['typeEmployee'] === 'PR' && $var['history'][0]['responsible'] === 'VAE';
				case 'CTH':
					return $var['state'] === 1;
			}
		});	
		return new JsonResponse(['status' => true, 'reemployment' => array_values($filtered)]);
	}

	//LISTAR DATOS DE REVINCULACIÓN DE UN USUARIO CON EL ID DEL USUARIO
	#[Route('/contract/list-reemployment/{id}', name:'app_contract_reemployment_listUser')]
	public function listReemploymentUser(ManagerRegistry $doctrine, Request $request, int $id ) : JsonResponse
	{
		$token = $request->query->get('token');
		$user = $doctrine->getRepository(User::class)->find($id);
		
		if(!$user){
			return new JsonResponse(['status' => false, 'message' => 'No se encontró el usuario']);
		}

		$query = $doctrine->getManager()->createQueryBuilder();
		$query
			->select('c')
			->from('App\Entity\Reemployment', 'c')
			->where('c.finalDate >= :expirationPeriod')
			->andWhere('c.user = :user')
			->setParameters(array('expirationPeriod'=>date('Y-m-d'), 'user'=>$user));
		$reemployment = $query->getQuery()->getResult();
		
		if (empty($reemployment)){
			return new JsonResponse(['status'=>false,'message'=>'No tiene revinculación activa']);
		}

		$reemployments = $doctrine->getRepository(Reemployment::class)->findBy(['user'=>$user]);
		if(empty($reemployments)){
			return new JsonResponse(['status'=>false,'message'=>'No se encontró solicitud de revinculación']);
		}

		// $queryContract = $doctrine->getManager()->createQueryBuilder();
		// $queryContract
		// 	->select('c')
		// 	->from('App\Entity\Contract', 'c')
		// 	->where('c.expirationContract >= :expirationDate')
		// 	->andWhere('c.user = :user')
		// 	->setParameters(array('expirationDate'=> date('Y-m-d'), 'user' => $user));
		// $contract = $queryContract->getQuery()->getResult();
        // if ($contract) {
		// 	$activedReemployment = $doctrine->getRepository(Reemployment::class)->findOneBy(['user' => $user]);
		// 	$activedReemployment->setState(2);
		// 	$doctrine->getManager()->persist($activedReemployment);
		// 	$doctrine->getManager()->flush();
        // }

		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{
			$response = [];

			foreach($reemployments as $reemployment){
				$user = $reemployment->getUser();
				$workDedication = $reemployment->getWorkDedication();
				// if($workDedication === 'TC'){$workDedication = 'Tiempo Completo';}
				// else{$workDedication = 'Medio Tiempo';}

				$response = [
					'id' => $reemployment->getId(),
					'period' => $reemployment->getPeriod(),
					'solicitude_date' => $reemployment->getSolicitudeDate()->format('Y-m-d'),
					'initial_date' => $reemployment->getInitialDate(),
					'final_date' => $reemployment->getFinalDate(),
					'hours' => $reemployment->getHours(),
					'salary' => $reemployment->getSalary(),
					'state' => $reemployment->getState(),
					'stateUser' => $reemployment->getStateUser(),
					'stateContract' => $reemployment->getStateContract(),
					'history' => json_decode($reemployment->getHistory(), true),
					'chargeId' => $reemployment->getCharges()->getId(),
					'chargeName' => $reemployment->getCharges()->getName(),
					'typeEmployee' => $reemployment->getCharges()->getTypeEmployee(),
					'chargeWorkDedication' => $workDedication,
					'chargeSalary' => $reemployment->getCharges()->getSalary(),
					'profileId' => $reemployment->getProfile()->getId(),
					'profileName' => $reemployment->getProfile()->getName(),
					'user' => $user->getNames().' '.$user->getLastNames(),
					'userId' => $user->getId(),
					'identification' => $user->getIdentification()
				];
			}
		}
		return new JsonResponse(['status' => true, 'reemployment' => $response]);
	}
	#[Route('/contract/saveReemployments', name:'app_save_reemployments')]
	public function saveUserReemployments(ManagerRegistry $doctrine, ValidateToken $vToken, Request $request) : JsonResponse
	{
		$token = $request->query->get('token');
		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$entityManager = $doctrine->getManager();
		$idsToChange = json_decode($request->getContent(), true);
		
		foreach ($idsToChange as $id) {
			$reemployment = $doctrine->getRepository(Reemployment::class)->find($id);
			//TODO: Revisar
			if (!$reemployment) {
				return new JsonResponse(['status' => false, 'message' => 'No se encontró solicitud de revinculación para el id ' . $id]);
			}
			$reemployment->setState($specialUser === 'VF' ? 1 : 0 );
		}

		//TODO: Revisar
		if($token === false){
			return new JsonResponse(['ERROR' => 'Token no válido']);
		}else{
			$newNotification = new Notification();
			$newNotification->setSeen(0);
			$relatedEntity = array(
				'applicantId'=>$user->getId(),
				'applicantName'=>$user->getNames()." ".$user->getLastNames(),
				'entity'=>'reemployment'
			);
			$newNotification->setRelatedEntity(json_encode($relatedEntity));

			switch($specialUser){
				case 'VF':
					$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'CTH','userType' => 8]);
					$newNotification->setUser($userForNotification);
					$newNotification->setMessage('Listado de revinculación personal administrativo.');							
					break;
				case 'DIRENF':
				case 'DIRASS':
				case 'VAE':
					$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'VF','userType' => 1]);
					$newNotification->setUser($userForNotification);
					$newNotification->setMessage('Listado de revinculación personal docente.');
					break;					
				}

			$entityManager->persist($newNotification);
		}
		$entityManager->flush();
		return new JsonResponse(['status'=>'Success','message'=>'Lista de revinculación enviada con exito']);
	}
	#[Route('/contract/approve-reemploymentsTeachers', name:'app_approve_reemploymentsTeachers')]
	public function approveReemploymentsTeachers(ManagerRegistry $doctrine, ValidateToken $vToken, Request $request): JsonResponse
	{
		$token = $request->query->get('token');
		$notificationId = $request->query->get('notificationId');
		$applicantId = $request->query->get('applicantId');
		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$idReemployment = json_decode($request->getContent(), true);
		
		$entityManager = $doctrine->getManager();

		$reemployment = $doctrine->getRepository(Reemployment::class)->find($idReemployment);
		$userSelected = $reemployment->getUser();
		$namesUserSelected = $userSelected->getNames().' '.$userSelected->getLastNames();
	
		if (!$reemployment) {
			return new JsonResponse(['status' => false, 'message' => 'No se encontró solicitud de revinculación para el id ' . $idReemployment]);
		}
		$reemployment->setState(1);
		$reemployment->setStateUser(3);

		if ($specialUser !== 'VF') {
			$newNotification = new Notification();
			$newNotification->setSeen(0);
			$userNames = $doctrine->getRepository(User::class)->find($applicantId);
			$userNames = $userNames->getNames();
			$relatedEntity = array(
				'id' => $idReemployment,
				'applicantId' => $applicantId,
				'applicantName' => $userNames,
				'entity' => 'reemployment'
			);
			$newNotification->setRelatedEntity(json_encode($relatedEntity));
	
			switch ($specialUser) {
				case 'DIRENF':
				case 'DIRASS':
				case 'VAE':
					$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser' => 'VF', 'userType' => 1]);
					$newNotification->setUser($userForNotification);
					$newNotification->setMessage('Solicita la aprobación del profesor. ' . $namesUserSelected);
					break;
			}
	
			$entityManager->persist($newNotification);
		}

		$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
		$notification->setSeen(0);
		$history = $reemployment->getHistory();
		date_default_timezone_set('America/Bogota');
		$addToHistory = json_encode(array(
			'user' => $user->getId(),
			'responsible' => $user->getSpecialUser(),
			'state' => 1, //Aprobado por VF
			'message' => 'La revinculación del trabajador fue aprobado por '.$user->getNames()." ".$user->getLastNames(),
			'date' => date('Y-m-d H:i:s'),
		));
		$newHistory = rtrim($history, ']').','.$addToHistory.']';
		$reemployment->setHistory($newHistory);
		// $entityManager = $doctrine->getManager();
		// $entityManager->persist($newNotification);
		$entityManager->flush();
		return new JsonResponse(['message'=>'Se ha aprobado la revinculación exitosamente']);

	}
	#[Route('contract/reject-reemploymentsTeachers', name:'app_reject_reemploymentsTeachers')]
	public function rejectReemploymentsTeachers(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
	{
		$token = $request->query->get('token');
		$notificationId = $request->query->get('notificationId');
		$applicantId = $request->query->get('applicantId');
		$rejectText = $request->request->get('rejectText');

		$user = $vToken->getUserIdFromToken($token);
		$specialUser = $user->getSpecialUser();
		$idRejected = $request->request->get('idRejected');

		$reemployment = $doctrine->getRepository(Reemployment::class)->find($idRejected);
	
		if (!$reemployment) {
			return new JsonResponse(['status' => false, 'message' => 'No se encontró solicitud de revinculación para el id ' . $idRejected]);
		}

		$reemployment->setState(3); //Rechazado por VF
		$newNotification = new Notification();
		$newNotification->setSeen(0);
		$userNames = $doctrine->getRepository(User::class)->find($applicantId);
	
		$userNames= $userNames->getNames();
		$relatedEntity = array(
			'applicantId'=>$applicantId,
			'applicantName'=>$userNames,
			'entity'=>'reemployment'
		);
		$newNotification->setRelatedEntity(json_encode($relatedEntity));
		switch($specialUser){
			case 'VF':
				$userForNotification = $doctrine->getRepository(User::class)->find($applicantId);
				$newNotification->setUser($userForNotification);
				$newNotification->setMessage('Revinculación del trabajador.'.$reemployment->getUser()->getNames().' rechazada');
				break;
		}
		$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
		$notification->setSeen(0);
		$history = $reemployment->getHistory();
		date_default_timezone_set('America/Bogota');
		$addToHistory = json_encode(array(
			'user' => $user->getId(),
			'responsible' => $user->getSpecialUser(),
			'state' => 3, //Rechazado por VF
			'message' => 'La revinculación del trabajador fue rechazada por '.$user->getNames()." ".$user->getLastNames(),
			'userInput'=> $rejectText,
			'date' => date('Y-m-d H:i:s'),
		));
		$newHistory = rtrim($history, ']').','.$addToHistory.']';
		$reemployment->setHistory($newHistory);
		$entityManager = $doctrine->getManager();
		$entityManager->persist($newNotification);
		$entityManager->flush();
		return new JsonResponse(['message'=>'Se ha rechazado la revinculación del personal docente']);
	}

	#[Route('/contract/listWorkers/{typeId}', name: 'app_list_teachers')]
	public function workers(int $typeId,ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
	{
		$token = $request->query->get('token');
		$user = $vToken->getUserIdFromToken($token);
		$userLogueado = $user->getSpecialUser();

		$users = $doctrine->getRepository(User::class)->findBy(['userType' => $typeId]);

		if($typeId === 1 ){
			$extraCTH = $doctrine->getRepository(User::class)->findOneBy(['userType' => 8]);
			$users[] = $extraCTH;
		}

		$userData = [];
		foreach ($users as $key =>$user) {
			$userData[] = [ 
				'id' => $user->getId(),
				'names' => $user->getNames(),
				'last_names' => $user->getLastNames(),
				'type_identification' => $user->getTypeIdentification(),
				'identification' => $user->getIdentification(),
				'email' => $user->getEmail(),
				'phone' => $user->getPhone(),
				'url_photo' => $user->getUrlPhoto(),
				'user_type' => $user->getUserType(),
				'special_user' => $user->getSpecialUser()
			];
		}
		return new JsonResponse($userData);
	}

	//----------------------------------------------------------------------------------------
	//----------------------------------------------------------------------------------------
	// DIRECT-CONTRACT
	#[Route('/contract/create-direct-contract', name:'app_create_direct_contract')]
	public function createDirectContract(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken) : JsonResponse
	{ 
		$token = $request->query->get('token');
		$entityManager = $doctrine->getManager();
		$data = $request->request->all();

    	$userLogueado = $vToken->getUserIdFromToken($token);
		$specialUser = $userLogueado->getSpecialUser();

		if($token === false){
			return new JsonResponse(['error' => 'Token no válido']);
		}else{

			$chargeId = $entityManager->getRepository(ContractCharges::class)->find($data['chargeId']);
			if(!$chargeId){
				throw $this->createNotFoundException('No level found for id' . $data['id']);
			}
			$profileId = $entityManager->getRepository(Profile::class)->find($data['profileId']);
			if(!$profileId){
				throw $this->createNotFoundException('No profile found for id' . $data['id']);
			}

			$requisitionId = $data['requisitionId'];
			$requisition = $entityManager->getRepository(Requisition::class)->find($requisitionId);

			$requisition->setState($specialUser === 'VF' ? 1: 0);

			$dataUserRequisition = $entityManager->getRepository(User::class)->find($data['user']);
			$namesUserSelected = $dataUserRequisition->getNames().''.$dataUserRequisition->getLastNames();

			$directContract = new DirectContract();
			$currentDate = new DateTime();

			$initialDate = $data['initial_date'];
			$finalDate = $data['final_date'];

			$solicitudeDate = new DateTime();
			$directContract -> setSolicitudeDate($solicitudeDate);

			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$initialDate)){
				$dateTimeInitial = new DateTime($initialDate);
				$directContract -> setInitialDate($dateTimeInitial ?? NULL);
			}	

			if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$finalDate)){
				$dateTimeFinal = new DateTime($finalDate);
 				$directContract -> setFinalDate($dateTimeFinal ?? NULL);
			}

			$directContract->setSolicitudeDate($currentDate);
			$directContract->setWorkDedication($data['work_dedication']);
			$directContract->setHours($data['hours']);
			$directContract->setDurationContract($data['duration']);
			$directContract->setSalary($data['salary']);

			$specificFunctions = $data['specific_functions'] ?? null;
			if ($specificFunctions === 'null') {
				$specificFunctions = null;
			}

			$directContract->setSpecificFunctions($specificFunctions);
			$directContract->setUser($userLogueado);
			$directContract->setRequisition($requisition);
			$directContract->setCharge($chargeId);
			$directContract->setProfile($profileId);
			$directContract->setStateContract(0);

			// Verificamos si el usuario especial es 'VF'
			if ($specialUser === 'VF') {
				$directContract->setState(1); //Activa
				$message = 'La contratación directa fue aprobada por Vicerrectoria Financiera y solicitada por ' . $userLogueado->getNames() . ' ' . $userLogueado->getLastNames();
			} else {
				$directContract->setState(0); //Pendiente aprobación por VF
				$message = 'La contratación directa fue solicitada por ' . $userLogueado->getNames() . ' ' . $userLogueado->getLastNames();
			}

			$currentYear = date('Y');
			$currentMonth = date('m');

			if ($currentMonth >= '1' && $currentMonth <= '6') {
				
				$directContract->setPeriod('A' . $currentYear);
			} elseif ($currentMonth >= '7' && $currentMonth <= '12') {
				$directContract->setPeriod('B' . $currentYear);
			}

      		date_default_timezone_set('America/Bogota');
			$addToHistory = json_encode(array(array(
				'user' => $userLogueado->getId(),
				'responsible' => $userLogueado->getSpecialUser(),
				'state' => $specialUser === 'VF' ? 1 : 0,
				'message' => $message,
				'date' => date('Y-m-d H:i:s'),
			)));
			$directContract->setHistory($addToHistory);

			$entityManager->persist($directContract);
			$entityManager->flush();

			$newNotification = new Notification();
			$newNotification->setSeen(0);
			$relatedEntity = array(
				'id' => $directContract->getId(),
				'applicantId' => $userLogueado->getId(),
				'applicantName'=>$userLogueado->getNames()." ".$userLogueado->getLastNames(),
				'entity'=>'directContract'
			);
			$newNotification->setRelatedEntity(json_encode($relatedEntity));
			switch($specialUser){
				case 'CPSI':
				case 'REC':
				case 'CPB':
				case 'DIRENF':
				case 'DIRASS':
				case 'CRCAD':
				case 'AOASIC':
				case 'CTH':
				case 'VB':
				case 'VAE':
				case 'VII':
				case 'ASIAC':
					$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'VF','userType' => 1]);
					$newNotification->setUser($userForNotification);
					$newNotification->setMessage('Solicita la aprobación de una solicitud de contratación directa de '.$namesUserSelected);
					break;
				case 'VF':
					$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'CTH','userType'=>8]);
					$newNotification->setUser($userForNotification);
					$newNotification->setMessage('Solicitud de contratación directa APROBADA - Revisar módulo de contratación');
					break;
			}

			$entityManager->persist($newNotification);

			// Obtenemos la requisición y el usuario
			$dataUserRequisition = $entityManager->getRepository(User::class)->find($data['user']);
			$existingUserInRequisition = $entityManager->getRepository(UsersInRequisition::class)->findOneBy([
				'requisition' => $requisition
			]);

			// Si existe la relación, actualizamos el usuario; si no, lanzamos una excepción
			if ($existingUserInRequisition) {
				$existingUserInRequisition->setUser($dataUserRequisition);
				if ($specialUser === 'VF') {
					$existingUserInRequisition->setState(1);
				}
				$entityManager->persist($existingUserInRequisition);
			} else {
				throw $this->createNotFoundException('No se encontró UsersInRequisition para la requisición dada.');
			}

			$entityManager->flush();

		}
    	return new JsonResponse(['status'=>'Success','message'=>'Contratación directa creada con éxito']);
	}

	//LISTAR DATOS DE CONTRATACIÓN DIRECTA CON EL ID DEL USUARIO
	#[Route('/contract/list-direct-contract/{id}', name:'app_contract_list_direct_contract')]
	public function listDirectContract(ManagerRegistry $doctrine, Request $request, int $id): JsonResponse
	{
		$token = $request->query->get('token');
		$user = $doctrine->getRepository(User::class)->find($id);
		$entityManager = $doctrine->getManager();

		if($token === false){
			return new JsonResponse(['ERROR'=>'Token no válido']);
		}else{
			if(!$user){
				return new JsonResponse(['status'=>false, 'message'=>'No se encontró el usuario']);
			}
			$directContract = $doctrine->getRepository(DirectContract::class)->findBy(['user'=>$user]);
			if(empty($directContract)){
				return new JsonResponse(['status'=>false, 'message'=>'No se encontró la contratación directa']);
			}else{ 	
				foreach($directContract as $directContract){
					$requisition = $directContract->getRequisition();
					$user = $directContract->getUser();

					$existingUserInRequisition = $entityManager->getRepository(UsersInRequisition::class)->findOneBy([
						'requisition' => $requisition
					]);
					$stateUsersInRequisition = $existingUserInRequisition->getState();
					$usersInRequisition = $existingUserInRequisition->getUser();

					$directContract = [
						'id' => $directContract->getId(),
						'work_dedication' => $directContract->getWorkDedication(),
						'hours' => $directContract->getHours(),
						'initial_date' => $directContract->getInitialDate()->format('Y-m-d'),
						'final_date' => $directContract->getFinalDate()->format('Y-m-d'),
						'duration' => $directContract->getDurationContract(),
						'specific_functions' => $directContract->getSpecificFunctions(),
						'salary' => $directContract->getSalary(),
						'solicitude_date' => $directContract->getSolicitudeDate()->format('Y-m-d'),
						'state' => $directContract->getState(),
						'history' => $directContract->getHistory(),
						'chargeId' => $directContract->getCharge()->getId(),
						'chargeName' => $directContract->getCharge()->getName(),
						'typeEmployee' => $directContract->getCharge()->getTypeEmployee(),
						'profileId' => $directContract->getProfile()->getId(),
						'profileName' => $directContract->getProfile()->getName(),
						'stateContract' => $directContract->getStateContract(),

						'type_requisition' => $requisition->getTypeRequisition(),
						'type_contract' => $requisition->getTypeContract(),
						'type_anotherIF' => $requisition->getTypeAnotherif(),
						'names_charge' => $requisition->getNamesCharge(),
						'justification' => $requisition->getJustification(),
						'usersInRequisition' => $usersInRequisition->getId(),
						'identificationUserInRequisition' => $usersInRequisition->getIdentification(),
						'namesUserInRequisition' => $usersInRequisition->getNames().' '.$usersInRequisition->getLastNames(),
						'stateUsersInRequisition' => $stateUsersInRequisition,

						'user' => $user->getNames().' '.$user->getLastNames(),
						'typeIdentification' => $user->getTypeIdentification(),
						'identification' => $user->getIdentification(),
						'userId' => $user->getId(),
						'email' => $user->getEmail(),
						'phone' => $user->getPhone()
					];
				}
			}
			return new JsonResponse(['status' => true, 'directContract_data' => $directContract]);
		}
	}

	//LISTAR DATOS DE CONTRATACIÓN DIRECTA CON EL ID DE LA CONTRATACIÓN DIRECTA
	#[Route('/contract/get-direct-contract/{id}', name:'app_contract_get_direct_contract')]
	public function getDirectContract(ManagerRegistry $doctrine, int $id): JsonResponse
	{
		$entityManager = $doctrine->getManager();
		$directContract = $doctrine->getRepository(DirectContract::class)->find($id);
		if (!$directContract) {
				return new JsonResponse(['status' => false, 'message' => 'No se encontró la contratación directa']);
			}
		$requisition = $directContract->getRequisition();
		$user = $directContract->getUser();

		$existingUserInRequisition = $entityManager->getRepository(UsersInRequisition::class)->findOneBy([
			'requisition' => $requisition
		]);
		$stateUsersInRequisition = $existingUserInRequisition->getState();
		$usersInRequisition = $existingUserInRequisition->getUser();

		$directContractData = [
			'id' => $directContract->getId(),
			'work_dedication' => $directContract->getWorkDedication(),
			'hours' => $directContract->getHours(),
			'initial_date' => $directContract->getInitialDate()->format('Y-m-d'),
			'final_date' => $directContract->getFinalDate()->format('Y-m-d'),
			'duration' => $directContract->getDurationContract(),
			'specific_functions' => $directContract->getSpecificFunctions(),
			'salary' => $directContract->getSalary(),
			'solicitude_date' => $directContract->getSolicitudeDate()->format('Y-m-d'),
			'state' => $directContract->getState(),
			'history' => $directContract->getHistory(),
			'chargeId' => $directContract->getCharge()->getId(),
			'chargeName' => $directContract->getCharge()->getName(),
			'typeEmployee' => $directContract->getCharge()->getTypeEmployee(),
			'profileId' => $directContract->getProfile()->getId(),
			'profileName' => $directContract->getProfile()->getName(),
			'stateContract' => $directContract->getStateContract(),

			'type_requisition' => $requisition->getTypeRequisition(),
			'type_contract' => $requisition->getTypeContract(),
			'type_anotherIF' => $requisition->getTypeAnotherif(),
			'names_charge' => $requisition->getNamesCharge(),
			'justification' => $requisition->getJustification(),
			'usersInRequisition' => $usersInRequisition->getId(),
			'identificationUserInRequisition' => $usersInRequisition->getIdentification(),
			'namesUserInRequisition' => $usersInRequisition->getNames().' '.$usersInRequisition->getLastNames(),
			'stateUsersInRequisition' => $stateUsersInRequisition,

			'user' => $user->getNames().' '.$user->getLastNames(),
			'typeIdentification' => $user->getTypeIdentification(),
			'identification' => $user->getIdentification(),
			'userId' => $user->getId(),
			'email' => $user->getEmail(),
			'phone' => $user->getPhone()
		];
		return new JsonResponse(['status' => true, 'directContract_data' => $directContractData]);
	}

  #[Route('/contract/allDirectContract', name:'app_contract_all_directContract')]
  public function listAllDirectContract(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
  {
	$token = $request->query->get('token');
	$userLogueado = $vToken->getUserIdFromToken($token);
	$entityManager = $doctrine->getManager();
	$data = $request->request->all();

	$isAll = filter_var($data['isAll'], FILTER_VALIDATE_BOOLEAN);

	if($token === false){
		return new JsonResponse(['ERROR' => 'Token no Válido']);
	}else{
		if($isAll){
			$allDirectContracts = $doctrine->getRepository(DirectContract::class)->findAll();
		}else{
			$query = $doctrine->getManager()->createQueryBuilder();
			$query
				->select('dc')
				->from('App\Entity\DirectContract', 'dc')
				->where('dc.finalDate >= :expirationDate')
				->setParameters(array('expirationDate'=>date('Y-m-d')));
			
			$allDirectContracts = $query->getQuery()->getResult();
		}

		if(empty($allDirectContracts)){
			return new JsonResponse(['status'=>false, 'message'=>'No se encontraron contrataciones directas']);
		}
		foreach($allDirectContracts as $allDirectContract){
			$requisition = $allDirectContract->getRequisition();
    		$user = $allDirectContract->getUser();

			$existingUserInRequisition = $entityManager->getRepository(UsersInRequisition::class)->findOneBy([
				'requisition' => $requisition
			]);
			
			$stateUsersInRequisition = $existingUserInRequisition->getState();
			$usersInRequisition = $existingUserInRequisition->getUser();

			$directContractData[] = [
				'id' => $allDirectContract->getId(),
				'work_dedication' => $allDirectContract->getWorkDedication(),
				'hours' => $allDirectContract->getHours(),
				'initial_date' => $allDirectContract->getInitialDate()->format('Y-m-d'),
				'final_date' => $allDirectContract->getFinalDate()->format('Y-m-d'),
				'duration' => $allDirectContract->getDurationContract(),
				'specific_functions' => $allDirectContract->getSpecificFunctions(),
				'salary' => $allDirectContract->getSalary(),
				'solicitude_date' => $allDirectContract->getSolicitudeDate()->format('Y-m-d'),
				'state' => $allDirectContract->getState(),
				'history' => json_decode($allDirectContract->getHistory(),true),
				'chargeId' => $allDirectContract->getCharge()->getId(),
				'chargeName' => $allDirectContract->getCharge()->getName(),
				'typeEmployee' => $allDirectContract->getCharge()->getTypeEmployee(),
				'profileId' => $allDirectContract->getProfile()->getId(),
				'profileName' => $allDirectContract->getProfile()->getName(),
				'stateContract' => $allDirectContract->getStateContract(),
				'type_requisition' => $requisition->getTypeRequisition(),
				'type_contract' => $requisition->getTypeContract(),
				'type_anotherIF' => $requisition->getTypeAnotherif(),
				'names_charge' => $requisition->getNamesCharge(),
				'justification' => $requisition->getJustification(),
				'userId' => $usersInRequisition->getId(),
				'identification' => $usersInRequisition->getIdentification(),
				'user' => $usersInRequisition->getNames().' '.$usersInRequisition->getLastNames(),
				'email' => $usersInRequisition->getEmail(),
				'phone' => $usersInRequisition->getPhone(),
				'stateUsersInRequisition' => $stateUsersInRequisition,
				'period'=>$allDirectContract->getPeriod(),

				'userResponsible' => $user->getNames().' '.$user->getLastNames(),
				'typeIdentificationResponsible' => $user->getTypeIdentification(),
				'identificationResponsible' => $user->getIdentification(),
				'userIdResponsible' => $user->getId(),
				'emailResponsible' => $user->getEmail(),
				'phoneResponsible' => $user->getPhone()
			];
		}
	}
	return new JsonResponse(['status'=>true, 'allDirectContracts' => $directContractData]);
  }

  #[Route('/contract/approve-directContract', name:'app_approve_directContract')]
  public function approveDirectContract(ManagerRegistry $doctrine, ValidateToken $vToken, Request $request): JsonResponse
  {
	$token = $request->query->get('token');
	$notificationId = $request->query->get('notificationId');
	$applicantId = $request->query->get('applicantId');
	$user = $vToken->getUserIdFromToken($token);
	$specialUser = $user->getSpecialUser();
	$idDirectContract = json_decode($request->getContent(), true);

	$entityManager = $doctrine->getManager();

	$directContract = $doctrine->getRepository(DirectContract::class)->find($idDirectContract);
	$idRequisition = $directContract->getRequisition();
	$requisition = $entityManager->getRepository(Requisition::class)->find($idRequisition);
	$requisition->setState(1); //Aprobada requisición


	if(!$directContract){
		return new JsonResponse(['status'=>false, 'message'=>'No se encontró solicitud de contratación directa']);
	}

	$directContract->setState(1);

	$existingUserInRequisition = $entityManager->getRepository(UsersInRequisition::class)->findOneBy([
		'requisition' => $requisition
	]);

	$usersInRequisition = $existingUserInRequisition->getUser();
	$namesUserSelected = $usersInRequisition->getNames().' '.$usersInRequisition->getLastNames();

	// Si existe la relación, actualizamos el usuario; si no, lanzamos una excepción
	if ($existingUserInRequisition) {
		$existingUserInRequisition->setState(1);
		$entityManager->persist($existingUserInRequisition);
	} else {
		throw $this->createNotFoundException('No se encontró UsersInRequisition para la requisición dada.');
	}

	$newNotification = new Notification();
	$newNotification->setSeen(0);
	$userApplicant = $doctrine->getRepository(User::class)->find($applicantId);

	$userNames = $userApplicant->getNames();
	$relatedEntity = array(
		'id' => $idDirectContract,
		'applicantId' => $applicantId,
		'applicantName' => $userNames,
		'entity'=>'directContract'
	);
	$newNotification->setRelatedEntity(json_encode($relatedEntity));
	switch($specialUser){
		case 'DIRENF':
		case 'DIRASS':
		case 'VAE':
		case 'AOASIC':
		case 'ASIAC':
			$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'VF', 'userType'=>1]);
			$newNotification->setUser($userForNotification);
			$newNotification->setMessage('Solicita la aprobación de una contratación directa de '.$namesUserSelected);
			break;
		case 'VF':
			$userForNotification = $doctrine->getRepository(User::class)->findOneBy(['specialUser'=>'CTH','userType'=>8]);
			$newNotification->setUser($userForNotification);
			$newNotification->setMessage('Aprobación del usuario.'. $namesUserSelected);
			break;
	}
	$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
	$notification->setSeen(1);
	$history = $directContract->getHistory();
	date_default_timezone_set('America/Bogota');
	$addToHistory = json_encode(array(
		'user' => $user->getId(),
		'responsible' => $user->getSpecialUser(),
		'state' => 1, //Aprobado por VF
		'message' => 'La solicitud de contratación directa del trabajador fue aprobado por '.$user->getNames()." ".$user->getLastNames(),
		'date' => date('Y-m-d H:i:s'),
	));
	$newHistory = rtrim($history, ']').','.$addToHistory.']';
	$directContract->setHistory($newHistory);
	$entityManager->persist($newNotification);
	$entityManager->flush();
	return new JsonResponse(['message'=>'Se ha aprobado la solicitud de contratación directa exitosamente']);
  }
  #[Route('contract/reject-directContract', name:'app_reject_directContract')]
  public function rejectDirectContract(ManagerRegistry $doctrine, Request $request, ValidateToken $vToken): JsonResponse
  {
	$token = $request->query->get('token');
	$directContractId = $request->query->get('directContractId');
	$notificationId = $request->query->get('notificationId');
	$applicantId = $request->query->get('applicantId');
	$rejectText = $request->request->get('rejectText');

	$entityManager = $doctrine->getManager();

	$user = $vToken->getUserIdFromToken($token);
	$specialUser = $user->getSpecialUser();

	$directContract = $doctrine->getRepository(DirectContract::class)->find($directContractId);
	$idRequisition = $directContract->getRequisition();
	$requisition = $entityManager->getRepository(Requisition::class)->find($idRequisition);
	$requisition->setState(2); //Requisicion rechazada
	$userSelected = $directContract->getUser();
	$namesUserSelected = $userSelected->getNames().''.$userSelected->getLastNames();

	$existingUserInRequisition = $entityManager->getRepository(UsersInRequisition::class)->findOneBy([
		'requisition' => $requisition
	]);

	// Si existe la relación, actualizamos el usuario; si no, lanzamos una excepción
	if ($existingUserInRequisition) {
		$existingUserInRequisition->setState(3);
		$entityManager->persist($existingUserInRequisition);
	} else {
		throw $this->createNotFoundException('No se encontró UsersInRequisition para la requisición dada.');
	}

	if(!$directContract){
		return new JsonResponse(['status'=>false,'message'=>'No se encontró solicitud de contratación directa']);
	}
	$directContract->setState(4); //Rechazado por VF
	$newNotification = new Notification();
	$newNotification->setSeen(0);
	$userNames = $doctrine->getRepository(User::class)->find($applicantId);

	$userNames= $userNames->getNames();
	$relatedEntity = array(
		'id'=>$directContractId,
		'applicantId'=>$applicantId,
		'applicantName'=>$userNames,
		'entity'=>'directContract'
	);
	$newNotification->setRelatedEntity(json_encode($relatedEntity));
	switch($specialUser){
		case 'VF':
			$userForNotification = $doctrine->getRepository(User::class)->find($applicantId);
			$newNotification->setUser($userForNotification);
			$newNotification->setMessage('Contratación directa del trabajador.'.$namesUserSelected.' rechazada');
			break;
	}
	$notification = $doctrine->getRepository(Notification::class)->find($notificationId);
	$notification->setSeen(0);
	$history = $directContract->getHistory();
	date_default_timezone_set('America/Bogota');
	$addToHistory = json_encode(array(
		'user' => $user->getId(),
		'responsible' => $user->getSpecialUser(),
		'state' => 3, //Rechazado por VF
		'message' => 'La solicitud de contratación directa del trabajador fue rechazada por '.$user->getNames()." ".$user->getLastNames(),
		'userInput'=> $rejectText,
		'date' => date('Y-m-d H:i:s'),
	));
	$newHistory = rtrim($history, ']').','.$addToHistory.']';
	$directContract->setHistory($newHistory);
	$entityManager->persist($newNotification);
	$entityManager->flush();
	return new JsonResponse(['message'=>'Se ha rechazado la solicitud de contratación directa de '.$namesUserSelected]);
  }

  #[Route('contract/generate-dataBase-excel', name: 'app_contract_generate_dataBase_excel')]
  public function generateDataBaseExcel(Request $request, ManagerRegistry $doctrine): BinaryFileResponse
  {
	  $token = $request->query->get('token');
	  $data = $request->request->all();

	  $period = $data['period'];
	  // Validación del token
	  if ($token === false) {
		  throw new \Exception('Token no válido'); // Puedes manejar los errores de otra manera si prefieres
	  }

	  if(!$period){
		throw new \Exception('Periodo no válido'); 
	  }
  
	  // Obtener el EntityManager
	  $conn = $doctrine->getManager()->getConnection();
  
	  // Consulta SQL para obtener los datos 
	  $sql = "
		SELECT 
			CASE 
				WHEN u.user_type = 1 THEN 'Administrativo'
				WHEN u.user_type = 2 THEN 'Docente'
				ELSE 'Otro' -- Puedes agregar un valor por defecto si lo necesitas
		END AS user_role,
			u.names, 
			u.last_names, 
			u.identification, 
			COALESCE(r.period, dr.period) AS period, 
			CASE 
				WHEN r.user_id IS NOT NULL AND dr.requisition_id IS NULL THEN 'Revinculacion' 
				WHEN dr.requisition_id IS NOT NULL AND r.user_id IS NULL THEN 'ContratacionDirecta'
				WHEN r.user_id IS NOT NULL AND dr.requisition_id IS NOT NULL THEN 'Ambos'
				ELSE 'Desconocido'
			END AS tipo_contrato,
			
			-- Datos personales
			JSON_UNQUOTE(JSON_EXTRACT(pd.place_of_expedition, '$.nom_mpio')) AS LUGAR_EXPEDICION,
			pd.expedition_date AS FECHA_EXPEDICION,
			pd.birthday AS FECHA_NACIMIENTO,
			JSON_UNQUOTE(JSON_EXTRACT(pd.place_of_birth, '$.nom_mpio')) AS LUGAR_NACIMIENTO,
			JSON_UNQUOTE(JSON_EXTRACT(pd.place_of_birth, '$.cod_mpio')) AS ID_MUNICIPIO_NACIMIENTO,
			
			-- Información académica
			act.academic_modality AS id_nivel_maxestudio,
			act.title_name AS titulo_recibido,
			act.date AS fecha_grado,
			act.is_foreign_university AS titulo_convalidado,
			act.name_university AS nombre_institucion_estudio,
			act.program_methodology AS id_metodologia_programa,
			
			-- Contrato y dedicación
			con.type_contract AS id_tipo_contrato,
			con.work_dedication AS id_dedicacion,
			con.weekly_hours AS horas_dedicacion_semestre,
			con.salary AS asignacion_basica_mensual,

			-- Porcentajes (pueden ser calculados después si hay valores)
			0 AS porcentaje_docencia,
			0 AS porcentaje_investigacion,
			0 AS porcentaje_administrativa,
			0 AS porcentaje_extension,
			0 AS porcentaje_otras_actividades,

			-- Información de contacto
			pd.residence_address AS direccion,
			u.phone AS celular,
			u.email AS correo_personal,
			
			-- Información adicional
			pd.marital_status AS estado_civil,
			pd.blood_type AS rh,
			
			-- Pregrado (si existe)
			pregrado.title_name_pregrado AS titulo_de_pregrado,
			pregrado.name_university_pregrado AS universidad_donde_estudio,
			0 AS Pais_donde_estudio,
			pregrado.date_pregrado AS fecha_de_grado_pregrado,
			
			-- Experiencia (se puede sumar después si no es relevante ahora)
			CONCAT('[', GROUP_CONCAT(SUBSTRING(te.work_dates, 2, LENGTH(te.work_dates) - 2) SEPARATOR ', '), ']') AS teaching_dates,
			0 AS años_de_experiencia_docente,
			GROUP_CONCAT(DISTINCT act.name_university SEPARATOR ', ') AS instituciones,
			CONCAT('[', GROUP_CONCAT(SUBSTRING(w.work_dates, 2, LENGTH(w.work_dates) - 2) SEPARATOR ', '), ']') AS work_dates,
			0 AS años_de_experiencia_profesional,
			GROUP_CONCAT(DISTINCT w.company_name SEPARATOR ', ') AS empresas,
			0 AS Escalafon_de_Colciencias,
			
			-- Primera contratación de la historia del usuario
			first_contract.first_work_start AS primera_contratacion_unicatolica_del_sur_en_yeshua,
			
			-- Programa al que pertenece
			0 AS Programa_al_que_pertenece,

			-- Nivel de inglés
			lg.levelLanguage AS nivel_de_ingles_actual,

			-- Fecha de contratos del periodo seleccionado
			con.work_start AS Fecha_de_contrato_inicio,
			con.expiration_contract AS Fecha_de_contrato_final,

			-- Caja de compensación
			'CONFAMILIAR' AS CAJA_DE_COMPENSACION,

			-- Datos personales
			pd.eps AS Eps,
			pd.pension AS Fondo_de_Pensiones,
			'Colmena' AS Arl,
			'Activo' AS Estado_del_profesor,
			0 AS También_tiene_contrato_administrativo,
			pd.bank_name AS Banco,
			pd.bank_account_number AS No_Cuenta,
			pd.gender AS Sexo

			FROM user u
			LEFT JOIN reemployment r ON u.id = r.user_id AND r.period LIKE '%$period%'
			LEFT JOIN users_in_requisition ur ON u.id = ur.user_id
			LEFT JOIN direct_contract dr ON dr.requisition_id = ur.requisition_id AND dr.period LIKE '%$period%'
			LEFT JOIN personal_data pd ON u.id = pd.user_id

			-- Obtener el máximo nivel académico del usuario
			LEFT JOIN (
				SELECT 
					user_id,
					MAX(
						CASE 
							WHEN academic_modality = 'PDO' THEN 9
							WHEN academic_modality = 'DOC' THEN 8
							WHEN academic_modality = 'MG' THEN 7
							WHEN academic_modality = 'ESP' THEN 6
							WHEN academic_modality = 'UN' THEN 5
							WHEN academic_modality = 'TCE' THEN 4
							WHEN academic_modality = 'TC' THEN 3
							WHEN academic_modality = 'TP' THEN 2
							WHEN academic_modality = 'AU' THEN 1
						END
					) AS nivel_estudio
				FROM academic_training
				GROUP BY user_id
			) AS max_academic_modality ON u.id = max_academic_modality.user_id
			LEFT JOIN academic_training act ON u.id = act.user_id AND (
				CASE 
					WHEN act.academic_modality = 'PDO' THEN 9
					WHEN act.academic_modality = 'DOC' THEN 8
					WHEN act.academic_modality = 'MG' THEN 7
					WHEN act.academic_modality = 'ESP' THEN 6
					WHEN act.academic_modality = 'UN' THEN 5
					WHEN act.academic_modality = 'TCE' THEN 4
					WHEN act.academic_modality = 'TC' THEN 3
					WHEN act.academic_modality = 'TP' THEN 2
					WHEN act.academic_modality = 'AU' THEN 1
				END = max_academic_modality.nivel_estudio
			)
			-- Pregrado (solo si es modalidad universitaria)
			LEFT JOIN (
				SELECT 
					user_id,
					title_name AS title_name_pregrado,
					name_university AS name_university_pregrado,
					date AS date_pregrado
				FROM academic_training
				WHERE academic_modality = 'UN'
			) AS pregrado ON u.id = pregrado.user_id

			-- Información de contrato
			LEFT JOIN contract con ON u.id = con.user_id AND con.period LIKE '%$period%'

			-- Subconsulta para obtener la primera fecha de contrato
			LEFT JOIN (
				SELECT 
					user_id,
					MIN(work_start) AS first_work_start
				FROM contract
				GROUP BY user_id
			) AS first_contract ON u.id = first_contract.user_id

			-- Información de idioma
			LEFT JOIN language lg ON u.id = lg.user_id

			-- Experiencia profesional
			LEFT JOIN work_experience w ON u.id = w.user_id

			-- Experiencia docente
			LEFT JOIN teaching_experience te ON u.id = te.user_id

			WHERE 
				(r.period IS NOT NULL OR dr.period IS NOT NULL)
				OR u.identification IN (
					'79737751', '1085278685', '1085334503', '1085299477', 
					'1085293813', '1085278208', '13013054', '1004543288', 
					'1085336790', '98400008', '1085292308'
				)
			GROUP BY u.id
			ORDER BY 
				CASE 
					WHEN u.identification IN (
						'79737751', '1085278685', '1085334503', '1085299477', 
						'1085293813', '1085278208', '13013054', '1004543288', 
						'1085336790', '98400008', '1085292308'
					) THEN 1 
					ELSE 0 
				END ASC,
				u.names ASC
	  ";
  
   	  // Ejecutar la consulta con el periodo como parámetro
	  $stmt = $conn->executeQuery($sql);
	  //$stmt->execute(['period' => "%$period%"]);
	  $results = $stmt->fetchAllAssociative();

		// Procesar los resultados para calcular la experiencia profesional y docente
		$this->processResults($results);
	
	  // Crear la hoja de cálculo
	  $spreadsheet = new Spreadsheet();
	  $sheet = $spreadsheet->getActiveSheet();
  
	  // Agregar encabezados
	  $headers = [
		  'Tipo de vinculación','Nombre', 'Apellido', 'NUM_DOCUMENTO', 'Periodo', 'Tipo de Contrato' ,'LUGAR_EXPEDICION', 'FECHA_EXPEDICION' ,'FECHA_NACIMIENTO',
		  'LUGAR_NACIMIENTO', 'ID_MUNICIPIO_NACIMIENTO', 'ID_NIVEL_MAXESTUDIO',
		  'TITULO_RECIBIDO', 'FECHA_GRADO', 'TITULO_CONVALIDADO', 'NOMBRE_INSTITUCION_ESTUDIO',
		  'ID_METODOLOGIA_PROGRAMA', 'ID_TIPO_CONTRATO', 'ID_DEDICACION',
		  'HORAS_DEDICACION_SEMESTRE', 'ASIGNACION_BASICA_MENSUAL', 'PORCENTAJE_DOCENCIA',
		  'PORCENTAJE_INVESTIGACION', 'PORCENTAJE_ADMINISTRATIVA', 'PORCENTAJE_EXTENSION',
		  'PORCENTAJE_OTRAS_ACTIVIDADES', 'Direccion', 'Celular', 'Correo_Personal',
		  'Estado_Civil', 'RH', 'Titulo_de_Pregrado', 'Universidad donde estudio' ,'Pais en el que estudio',
		  'Fecha_de_grado', 'Años de Experiencia docente','Institución(es)','Años Experiencia profesional','Empresa(s)',
		  'Escalafón de Colciencias','Primera contratación Unicatólica del sur en Yeshua','Programa al que pertenece',
		  'Nivel_de_ingles_actual', 'Fecha inicial contrato', 'Fecha final contrato', 'Caja de compensación',
		  'Eps','Fondo de pensiones','ARL','Estado del profesor','Contrato administrativo?','Banco','No.Cuenta','Sexo',
		  'Nucleo Familiar', 'Mascotas' 
		  //'Nombres Hijo/a','Fecha de nacimiento','Edad Hijo/a','Tipo de masctoa','Otro tipo de mascota', 'Nombre mascota'
	  ];
	  $sheet->fromArray($headers, null, 'A1');

		// Aplica estilos a los encabezados
		$headerStyle = [
			'font' => [
				'bold' => true, // Negrita
				'size' => 12, // Tamaño de fuente
				'color' => ['rgb' => 'FFFFFF'], // Color de texto blanco
			],
			'fill' => [
				'fillType' => Fill::FILL_SOLID,
				'startColor' => [
					'rgb' => '4F81BD' // Color de fondo azul
				]
			],
			'alignment' => [
				'horizontal' => Alignment::HORIZONTAL_CENTER, // Centrado horizontal
				'vertical' => Alignment::VERTICAL_CENTER, // Centrado vertical
			],
		];

		// Ajusta el ancho de las columnas automáticamente
		foreach (range('A', 'Z') as $columnID) {
			$sheet->getColumnDimension($columnID)->setAutoSize(true);
		}

		// Ajusta el ancho de las columnas automáticamente para AA-AZ
		foreach (range('A', 'Z') as $first) {
			$columnID = 'A' . $first;
			$sheet->getColumnDimension($columnID)->setAutoSize(true);
		}

		// Ajusta el ancho de las columnas automáticamente para AA-AZ
		foreach (range('B', 'C') as $first) {
			$columnID = 'B' . $first;
			$sheet->getColumnDimension($columnID)->setAutoSize(true);
		}

		// Aplica estilos a todas las celdas de los encabezados
		$sheet->getStyle('A1:BC1')->applyFromArray($headerStyle);

		// Ajusta la altura de la fila de los encabezados
		$sheet->getRowDimension(1)->setRowHeight(35);
  
	  // Agregar los datos
	  $row = 2;
	  foreach ($results as $data) {
			unset($data['teaching_dates']);
		  unset($data['work_dates']);
		  $sheet->fromArray($data, null, 'A' . $row);
		  $row++;
	  }
  
	  // Guardar el archivo temporalmente
	  $writer = new WriterXlsx($spreadsheet);
	  $fileName = 'baseDatosSnies.xlsx';
	  $temp_file = tempnam(sys_get_temp_dir(), $fileName);
	  $writer->save($temp_file);
	  
	  // Retornar el archivo como respuesta para descarga
	  $response = new BinaryFileResponse($temp_file);
	  $response->setContentDisposition(
		  ResponseHeaderBag::DISPOSITION_ATTACHMENT,
		  $fileName
	  );
  
	  return $response;
  }

	private function calculateExperience($dates)
	{
    if (is_string($dates)) {
        $datesArray = json_decode($dates, true); // Decodifica si es un JSON string
    } else {
        $datesArray = $dates; // Ya es un array
    }

    if (!empty($datesArray) && is_array($datesArray)) {
        return $this->dateUtilities->timeWorked($datesArray, ['startDate', 'endDate']);
    }

    // Retorna el valor por defecto si no hay fechas válidas
    return '0 años, 0 meses y 0 días';
	}

	public function processResults(array &$results)
	{
			foreach ($results as &$data) {
					$data['años_de_experiencia_profesional'] = $this->calculateExperience($data['work_dates'], 'work');
					$data['años_de_experiencia_docente'] = $this->calculateExperience($data['teaching_dates'], 'teaching');
			}
	}

	//-------------------------------------------------------------------------------------------------------------------------------------
	///--------------------------------------------- WORK CERTIFICATE ---------------------------------------------------------------------
	#[Route('contract/work-certificate', name:'app_contract_work_certificate')]
	public function workCertificate(Request $request, ManagerRegistry $doctrine, ValidateToken $vToken)
	{
		$token = $request->query->get('token');
		$entityManager = $doctrine->getManager();
		$user = $vToken->getUserIdFromToken($token);
	
		$data = json_decode($request->getContent(), true);

		$typeCharge = isset($data['typeCharge']) ? $data['typeCharge'] : '';
		$includeHistory = isset($data['history']) ? (bool)$data['history'] : false;
		$includeSalary = isset($data['salary']) ? (bool)$data['salary'] : false;
		$includeFunctions = isset($data['functions']) ? (bool)$data['functions'] : false;

		// Validación del token
		if (!$token) {
			throw new \Exception('Token no válido');
		}
	
    	// Obtener el último contrato del usuario
		$lastContract = $doctrine->getRepository(Contract::class)->findOneBy(
			['user' => $user],
			['workStart' => 'DESC']
		);

		if (!$lastContract) {
			return new JsonResponse([
				'status' => false,
				'message' => 'No se encontraron contratos para el usuario.'
			], 404);
		}

		// Obtener todos los contratos menos el último si se selecciona la opción de histórico
		$allContracts = [];
		if ($includeHistory) {
			$allContracts = $doctrine->getRepository(Contract::class)->createQueryBuilder('c')
				->where('c.user = :user')
				->andWhere('c.id != :lastContractId') // Excluir el último contrato
				->orderBy('c.workStart', 'ASC')
				->setParameter('user', $user->getId())
				->setParameter('lastContractId', $lastContract->getId()) // ID del último contrato
				->getQuery()
				->getResult();
		}

		$user = $doctrine->getRepository(User::class)->find($user);
		$userData = [
			'user' =>[
				'id' => $user->getId(),
				'fullname' => $user->getNames() . ' ' . $user->getLastNames(),
				'fullidentification' => $user->getTypeIdentification() . ' ' . $user->getIdentification()
			]
		];

		$personalData = $doctrine->getRepository(PersonalData::class)->findOneBy(['user' => $user->getId()]);
		$placeOfExpedition = $personalData->getPlaceOfExpedition();
		$jsonData = json_decode($placeOfExpedition, true);

		$userPersonalData = [
			'nom_mpio' => $jsonData['nom_mpio'] ?? null
		];

		$currentDate = new DateTime();
		$formattedCurrentDate = formatDate($currentDate->format('Y-m-d'));

		// Preparar datos del último contrato
		$lastContractData = prepareContractData($lastContract, $doctrine);

		$workDedication=json_decode($lastContract->getWorkDedication(), true);
		// Preparar datos para contratos históricos (si corresponde)
		$contractsHistoryData = [];
		if ($includeHistory) {
			foreach ($allContracts as $contract) {
				$assignmentContract = $doctrine->getRepository(ContractAssignment::class)->findBy(['contract' => $contract->getId()]);

				$assignmentsProfiles = [];
				$assignmentsCharges = [];
				foreach ($assignmentContract as $assignment) {
					$profile = $assignment->getProfile();
					$charge = $assignment->getCharge();

					if ($profile) {
						$assignmentsProfiles[] = [
							'id' => $profile->getId(),
							'name' => $profile->getName(),
						];
					}

					if ($charge) {
						$assignmentsCharges[] = [
							'id' => $charge->getId(),
							'name' => $charge->getName(),
						];
					}
				}

				$starDate =$contract->getWorkStart()->format('Y-m-d');
				$endDate = $contract->getExpirationContract()->format('Y-m-d');

				$contractsHistoryData[] = [
					'start_date' => formatDateShort($starDate),
					'end_date' => formatDateShort($endDate),
					'assignmentsProfiles' => $assignmentsProfiles,
					'assignmentsCharges' => $assignmentsCharges,
				];

			}
		}
		
		$html = $this->renderView('pdf/certificate.html.twig', [
			'ud' => [
				'id' => $userData['user']['id'],
				'fullname' => strtoupper($userData['user']['fullname']),
				'fullidentification' => $userData['user']['fullidentification']
			],
			'dp' => [
				'nom_mpio' => $userPersonalData['nom_mpio']
			],
			'contracts' => $lastContractData, // Enviar todos los contratos obtenidos
			'workDedication' => $workDedication,
			'contractsHistory' => $contractsHistoryData,
			'includeSalary' => $includeSalary,
			'includeHistory' => $includeHistory,
			'includeFunctions' => $includeFunctions,
			'formattedCurrentDate' => $formattedCurrentDate,
			'typeCharge' => $typeCharge
		]);

		// Configurar Dompdf
		$options = new Options();
		$options->set('defaultFont', 'Arial');
		$options->set('isRemoteEnabled', true);
		$dompdf = new Dompdf($options);
		$dompdf->loadHtml($html);
		$dompdf->setPaper('A4', 'portrait');
		$dompdf->render();

		// Generar la respuesta como PDF
		$pdfOutput = $dompdf->output();
		$response = new Response($pdfOutput);
		$response->headers->set('Content-Type', 'application/pdf');
		$response->headers->set('Content-Disposition', 'attachment;filename="work_certificate.pdf"');

		return $response;

		// $pdfContent = $this->pdfService->generatePdf($html);
	}
	//----------------------------------------------------------------------------------------
//-------------------------- CONSOLIDADO PERMISOS, LICENCIAS E INCAPACIDADES -------------
	#[Route('contract/generate-excel-pli', name:'app_contract_generate_excel_pli')]
	public function generateExcelPLI(Request $request, ManagerRegistry $doctrine): BinaryFileResponse
	{
		$token = $request->query->get('token');
		$data = $request->request->all();

		//$userId = $data['userId'];
		if ($token === false) {
			throw new \Exception('Token no válido'); // Puedes manejar los errores de otra manera si prefieres
		}

		// Obtener el EntityManager
		$conn = $doctrine->getManager()->getConnection();

		$sqlPermissions = "
		SELECT 
			permission.solicitude_date,
			user.identification,
			user.names,
			user.last_names,
			
			-- CASE para typePermission
			CASE 
				WHEN permission.type_permission = 'P' THEN 'Personal'
				WHEN permission.type_permission = 'L' THEN 'Laboral'
				ELSE permission.type_permission
			END AS Tipo_Permiso,
			
			-- CASE para typeCompensation
			CASE 
				WHEN permission.type_compensation = 'R' THEN 'Remunerado'
				WHEN permission.type_compensation = 'NR' THEN 'No Remunerado'
				ELSE permission.type_compensation
			END AS Tipo_compensacion,
			
			-- CASE para typeFlexibility
			CASE 
				WHEN permission.type_flexibility = 'JC' THEN 'Jornada continua'
				WHEN permission.type_flexibility = 'C' THEN 'Compensada'
				WHEN permission.type_flexibility = 'TC' THEN 'Trabajo desde casa'
				ELSE permission.type_flexibility
			END AS Tipo_flexibilidad,
			
			-- CASE para typeDatePermission
			CASE 
				WHEN permission.type_date_permission = 'H' THEN 'Por horas'
				WHEN permission.type_date_permission = 'D' THEN 'Por días'
				ELSE permission.type_date_permission
			END AS Fecha_permiso,

			permission.reason,
			
			-- Formato de fecha para 'date'
			DATE_FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(permission.dates_array, '$[0].date')) AS DATETIME), '%Y-%m-%d') AS date,
			
			-- Formato de hora para 'start_hour'
			DATE_FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(permission.dates_array, '$[0].start_hour')) AS DATETIME), '%h:%i %p') AS start_hour,
			
			-- Formato de hora para 'final_hour'
			DATE_FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(permission.dates_array, '$[0].final_hour')) AS DATETIME), '%h:%i %p') AS final_hour,
			DATE_FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(permission.dates_array, '$[0].initial_date')) AS DATETIME), '%Y-%m-%d') AS Fecha_inicial,
			DATE_FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(permission.dates_array, '$[0].final_date')) AS DATETIME), '%Y-%m-%d') AS Fecha_final,
			
			-- FECHAS DE COMPENSACIÓN
			DATE_FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(permission.dates_compensation, '$[0].dateCompensation')) AS DATETIME), '%Y-%m-%d') AS Fecha_Compensacion,
			DATE_FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(permission.dates_compensation, '$[0].startHourCompensation')) AS DATETIME), '%h:%i %p') AS Hora_inicial_Compensacion,
			DATE_FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(permission.dates_compensation, '$[0].finalHourCompensation')) AS DATETIME), '%h:%i %p') AS Hora_final_Compensacion,
			DATE_FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(permission.dates_compensation, '$[0].initialDateCompensation')) AS DATETIME), '%Y-%m-%d') AS Fecha_inicial_Compensacion,
			DATE_FORMAT(CAST(JSON_UNQUOTE(JSON_EXTRACT(permission.dates_compensation, '$[0].finalDateCompensation')) AS DATETIME), '%Y-%m-%d') AS Fecha_final_Compensacion
			
		FROM 
			permission
		JOIN 
			user ON permission.user_id = user.id
		WHERE 
			permission.state IN (1, 2)
		";

		$stmt = $conn->executeQuery($sqlPermissions);
		$resultsPermissions = $stmt->fetchAllAssociative();
		$stmt->free();

		$sqlLicenses = "
		SELECT li.solicitude_date, u.names, u.last_names, u.identification ,
		-- Case para type_compensation
		CASE
			WHEN li.type_compensation = 'R' THEN 'Remunerada'
			WHEN li.type_compensation = 'NR' THEN 'No Remunerada'
			ELSE li.type_compensation
		END AS Tipo_compensacion,
		-- Case para license
		CASE 
			WHEN li.license = 'ES' THEN 'Ejercicio del sufragio'
			WHEN li.license = 'JV' THEN 'Jurado votación'
			WHEN li.license = 'GC' THEN 'Grave calamidad doméstica'
			WHEN li.license = 'LL' THEN 'Licencia por luto'
			WHEN li.license = 'AE' THEN 'Asistir a entierros'
			WHEN li.license = 'LM' THEN 'Licencia maternidad'
			WHEN li.license = 'LP' THEN 'Licencia paternidad'
			WHEN li.license = 'LPC' THEN 'Licencia parental compartida'
			WHEN li.license = 'LPF' THEN 'Licencia parental flexible de tiempo parcial'
			WHEN li.license = 'DRA' THEN 'Descanso remunerado en caso de aborto'
			WHEN li.license = 'DL' THEN 'Descanso por lactancia'
			ELSE li.license
		END AS Tipo_licencia,
		li.reason, li.initial_date, li.final_date 
		FROM license li JOIN user u ON li.user_id = u.id 
		WHERE li.state IN (1,2);	
		";
		
		$stmtLicenses = $conn->executeQuery($sqlLicenses);
		$resultLicenses = $stmtLicenses->fetchAllAssociative();
		$stmtLicenses->free();

		$sqlIncapacities = "
		SELECT inc.solicitude_date, u.names, u.last_names, u.identification, inc.incapacity_date, inc.number_days_incapacity, 
		CASE
			WHEN inc.origin_incapacity = 'EG' THEN 'Enfermedad General'
			WHEN inc.origin_incapacity = 'L' THEN 'Laboral'
			ELSE inc.origin_incapacity
		END AS incapacidad_origen
		FROM incapacity inc JOIN user u ON inc.user_id = u.id
		WHERE inc.state IN (1,2);
		";

		$stmtIncapacities = $conn->executeQuery($sqlIncapacities);
		$resultIncapacities = $stmtIncapacities->fetchAllAssociative();
		$stmtIncapacities->free();

		$spreadsheet = new Spreadsheet();

		//----- Hoja para permisos
		$sheetPermission = $spreadsheet->getActiveSheet();
		$sheetPermission->setTitle('Permisos');

		$headersPermission = [
			'Fecha de solicitud', 'Identificación', 'Nombres', 'Apellidos', 'Tipo de permiso',
			'Tipo de compensación', 'Tipo de flexibilidad', 'Tipo de fecha', 'Razón permiso',
			'Fecha de permiso', 'Hora inicial', 'Hora final', 'Fecha inicial', 'Fecha final',
			'Fecha de compensación', 'Hora inicial compensación', 'Hora final compensación',
			'Fecha inicial compensación', 'Fecha final compensación'
		];

		$sheetPermission->fromArray($headersPermission, null, 'A1');
		// Aplica estilos a los encabezados
		$headerStyle = [
			'font' => [
				'bold' => true, // Negrita
				'size' => 12, // Tamaño de fuente
				'color' => ['rgb' => 'FFFFFF'], // Color de texto blanco
			],
			'fill' => [
				'fillType' => Fill::FILL_SOLID,
				'startColor' => [
					'rgb' => '4F81BD' // Color de fondo azul
				]
			],
			'alignment' => [
				'horizontal' => Alignment::HORIZONTAL_CENTER, // Centrado horizontal
				'vertical' => Alignment::VERTICAL_CENTER, // Centrado vertical
			],
		];

		// Ajusta el ancho de las columnas automáticamente
		foreach (range('A', 'S') as $columnID) {
			$sheetPermission->getColumnDimension($columnID)->setAutoSize(true);
		}

		// Aplica estilos a todas las celdas de los encabezados
		$sheetPermission->getStyle('A1:S1')->applyFromArray($headerStyle);

		// Ajusta la altura de la fila de los encabezados
		$sheetPermission->getRowDimension(1)->setRowHeight(35);

		// Agregar los datos
		$row = 2;
		foreach ($resultsPermissions as $data) {
			$sheetPermission->fromArray($data, null, 'A' . $row);
			$row++;
		}

		// Nueva hoja para licencias
		$sheetLicenses = $spreadsheet->createSheet();
		$sheetLicenses->setTitle('Licencias');
		$headersLicenses = [
			'Fecha de solicitud', 'Nombres', 'Apellidos', 'Identificación', 'Tipo Compensación',
			'Tipo de licencia', 'Razón', 'Fecha inicial', 'Fecha final'
		];

		// Ajusta el ancho de las columnas automáticamente
		foreach (range('A', 'S') as $columnID) {
			$sheetLicenses->getColumnDimension($columnID)->setAutoSize(true);
		}
		
		$sheetLicenses->fromArray($headersLicenses, null, 'A1');
		$sheetLicenses->getStyle('A1:I1')->applyFromArray($headerStyle);
		$sheetLicenses->getRowDimension(1)->setRowHeight(35);

		// Agregar datos de licencias
		$row = 2;
		foreach ($resultLicenses as $data) {
			$sheetLicenses->fromArray($data, null, 'A' . $row);
			$row++;
		}

		// Nueva hoja para Incapacidades
		$sheetIncapacities = $spreadsheet->createSheet();
		$sheetIncapacities->setTitle('Incapacidades');
		$headersIncapacities = [
			'Fecha de solicitud', 'Nombres', 'Apellidos', 'Identificación', 'Fecha incapacidad',
			'Número de días', 'Origen incapacidad'
		];

		foreach (range('A', 'S') as $columnID) {
			$sheetIncapacities->getColumnDimension($columnID)->setAutoSize(true);
		}
		
		$sheetIncapacities->fromArray($headersIncapacities, null, 'A1');
		$sheetIncapacities->getStyle('A1:G1')->applyFromArray($headerStyle);
		$sheetIncapacities->getRowDimension(1)->setRowHeight(35);

		// Agregar datos de licencias
		$row = 2;
		foreach ($resultIncapacities as $data) {
			$sheetIncapacities->fromArray($data, null, 'A' . $row);
			$row++;
		}
		
		// Guardar el archivo temporalmente
		$writer = new WriterXlsx($spreadsheet);
		$fileName = 'consolidadoGeneral.xlsx';
		$temp_file = tempnam(sys_get_temp_dir(), $fileName);
		$writer->save($temp_file);
		
		// Retornar el archivo como respuesta para descarga
		$response = new BinaryFileResponse($temp_file);
		$response->setContentDisposition(
			ResponseHeaderBag::DISPOSITION_ATTACHMENT,
			$fileName
		);

		return $response;
		
		}
	}

function prepareContractData($contract, $doctrine)
{
    $assignmentContract = $doctrine->getRepository(ContractAssignment::class)->findBy(['contract' => $contract->getId()]);

    $assignmentsProfiles = [];
    $assignmentsCharges = [];
    foreach ($assignmentContract as $assignment) {
        $profile = $assignment->getProfile();
        $charge = $assignment->getCharge();

        if ($profile) {
            $assignmentsProfiles[] = [
                'id' => $profile->getId(),
                'name' => $profile->getName(),
            ];
        }

        if ($charge) {
            $assignmentsCharges[] = [
                'id' => $charge->getId(),
                'name' => $charge->getName(),
            ];
        }
    }

    $salary = $contract->getSalary();
    $startDate = $contract->getWorkStart()->format('Y-m-d');
    $endDate = $contract->getExpirationContract()->format('Y-m-d');

    return [
        'contract' => [
            'id' => $contract->getId(),
            'type_contract' => $contract->getTypeContract(),
            'work_start' => formatDate($startDate),
            'initial_contract' => $contract->getInitialContract(),
            'expiration_contract' => formatDate($endDate),
            'work_dedication' => formatDate($endDate),
            'salary' => $salary,
            'salary_in_words' => numberToWords($salary),
            'weekly_hours' => $contract->getWeeklyHours(),
            'functions' => $contract->getFunctions(),
            'specific_functions' => $contract->getSpecificFunctions(),
            'contract_file' => $contract->getContractFile(),
            'contract_file_pdf' => $contract->getContractFilePdf(),
        ],
        'assignmentsProfiles' => $assignmentsProfiles,
        'assignmentsCharges' => $assignmentsCharges,
    ];
}

function numberToWords($num) {
    $ones = [
        0 => 'cero', 1 => 'un', 2 => 'dos', 3 => 'tres', 4 => 'cuatro', 
        5 => 'cinco', 6 => 'seis', 7 => 'siete', 8 => 'ocho', 9 => 'nueve', 
        10 => 'diez', 11 => 'once', 12 => 'doce', 13 => 'trece', 
        14 => 'catorce', 15 => 'quince', 16 => 'dieciséis', 17 => 'diecisiete', 
        18 => 'dieciocho', 19 => 'diecinueve'
    ];

    $tens = [
        20 => 'veinte', 30 => 'treinta', 40 => 'cuarenta', 50 => 'cincuenta', 
        60 => 'sesenta', 70 => 'setenta', 80 => 'ochenta', 90 => 'noventa'
    ];

    $hundreds = [
        100 => 'cien', 200 => 'doscientos', 300 => 'trescientos', 
        400 => 'cuatrocientos', 500 => 'quinientos', 600 => 'seiscientos', 
        700 => 'setecientos', 800 => 'ochocientos', 900 => 'novecientos'
    ];

    // Para millones
    if ($num < 20) return $ones[$num];
    if ($num < 100) return $tens[10 * floor($num / 10)] . (($num % 10 !== 0) ? ' y ' . $ones[$num % 10] : '');
    if ($num < 1000) return $hundreds[100 * floor($num / 100)] . (($num % 100 !== 0) ? ' ' . numberToWords($num % 100) : '');
    
    if ($num < 1000000) {
        return numberToWords(floor($num / 1000)) . ' mil' . (($num % 1000 !== 0) ? ' ' . numberToWords($num % 1000) : '');
    }

    if ($num < 2000000) { // Para 1.000.000 hasta 1.999.999
		return numberToWords(floor($num / 1000000)) . ' millon' . (($num % 1000000 !== 0) ? ' ' . numberToWords($num % 1000000) : '');
    } elseif ($num < 1000000000) {
        return numberToWords(floor($num / 1000000)) . ' millones' . (($num % 1000000 !== 0) ? ' ' . numberToWords($num % 1000000) : '');
    }
	return 'número demasiado grande';
}

function numberToText($num) {
    $ones = [
        1 => 'uno', 2 => 'dos', 3 => 'tres', 4 => 'cuatro', 5 => 'cinco', 
        6 => 'seis', 7 => 'siete', 8 => 'ocho', 9 => 'nueve', 10 => 'diez',
        11 => 'once', 12 => 'doce', 13 => 'trece', 14 => 'catorce', 15 => 'quince', 
        16 => 'dieciséis', 17 => 'diecisiete', 18 => 'dieciocho', 19 => 'diecinueve',
        20 => 'veinte', 21 => 'veintiuno', 22 => 'veintidós', 23 => 'veintitrés', 
        24 => 'veinticuatro', 25 => 'veinticinco', 26 => 'veintiséis', 
        27 => 'veintisiete', 28 => 'veintiocho', 29 => 'veintinueve', 30 => 'treinta',
        31 => 'treinta y uno'
    ];
    
    return $ones[$num];
}

function monthToText($month) {
    $months = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio',
        7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'
    ];
    
    return $months[$month];
}

function yearToText($year) {
    // Desglosa el año para obtener cada parte en palabras
    $thousands = floor($year / 1000) * 1000;
    $hundreds = $year % 1000;
    
    $yearWords = "dos mil";
    
    if ($hundreds > 0) {
        $yearWords .= " " . numberToWords($hundreds);
    }
    
    return $yearWords;
}

function formatDate($dateString) {
    try {
        $date = new DateTime($dateString);
        $day = (int)$date->format('d');
        $month = (int)$date->format('m');
        $year = (int)$date->format('Y');

        $dayInText = numberToText($day);
        $monthInText = monthToText($month);
        $yearInText = yearToText($year);

        return "{$dayInText} ({$day}) de {$monthInText} de {$year}";
    } catch (\Exception $e) {
        // Manejar la excepción si hay un problema con el formato de la fecha
        return "Fecha inválida";
    }
}

function formatDateShort($dateString) {
    try {
        $date = new DateTime($dateString);
        $day = (int)$date->format('d');
        $month = (int)$date->format('m');
        $year = (int)$date->format('Y');

        $monthInText = monthToText($month);

        return "{$day} de {$monthInText} de {$year}";
    } catch (\Exception $e) {
        // Manejar la excepción si hay un problema con el formato de la fecha
        return "Fecha inválida";
    }
}