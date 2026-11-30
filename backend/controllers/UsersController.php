<?php

namespace backend\controllers;

use backend\models\User;
use backend\models\UserSearch;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\filters\VerbFilter;
use Yii;
use common\services\UserService;
use yii\helpers\Json;
use yii\web\Response;
use common\models\UserComments;
use \backend\models\ChangePasswordForm;
use backend\models\NotificationModel;
use common\services\NotificationService;
use yii\bootstrap4\ActiveForm;

/**
 * UsersController implements the CRUD actions for User model.
 */
class UsersController extends BaseController
{

    /**
     * @inheritDoc
     */
    public function behaviors()
    {
        return array_merge(
            parent::behaviors(),
            [
                'verbs' => [
                    'class' => VerbFilter::className(),
                    'actions' => [
                        'delete' => ['POST'],
                        'remove-employer' => ['POST'],
                        'restore-employer'=> ['POST'],
                        'assign-existing-task' => ['POST'],
                        'assign-existing-investor' => ['POST'],
                        'assign-existing-project' => ['POST'],
                        'save-comment' => ['POST'],
                        'inline-change-status' => ['POST'],
                    ],
                ],
            ]
        );
    }

    /**
     * Lists all User models.
     *
     * @return string
     */
    public function actionIndex()
    {
        $hideInactive = ((Yii::$app->request->queryParams['UserSearch']['hide_inactive'] ?? '1') !== '0');

        $userService = new UserService();
        $tabsData    = $userService->getTabsDataForRoles(options: ['hide_inactive' => $hideInactive]);
        $countries = \common\models\User::getCountries();

        return $this->render('index', [
            'tabsData' => $tabsData,
            'countries' => $countries,
            'hideInactive' => $hideInactive,
        ]);
    }

    /**
     * Displays a single User model.
     * @param int $id ID
     * @return string
     * @throws NotFoundHttpException if the model cannot be found
     */
    public function actionView($id)
    {
        try {
            $model = $this->findModel($id);
            $countries = \common\models\User::getCountries();
            $isEmployee = $model->role === 'employee';

            $documentsProvider     = null;
            $sentTemplatesProvider = null;
            $projectsProvider      = null;
            $investorsProvider     = null;
            $tasksProvider         = null;

            if ($isEmployee) {
                $documentsProvider = new \yii\data\ActiveDataProvider([
                    'query'      => \common\models\UserDocument::find()->where(['user_id' => $model->id]),
                    'pagination' => false,
                    'sort'       => ['sortParam' => 'docs-sort', 'defaultOrder' => ['created_at' => SORT_DESC]],
                ]);

                $sentTemplatesProvider = new \yii\data\ActiveDataProvider([
                    'query'      => \common\models\UserSentTemplate::find()->where(['user_id' => $model->id]),
                    'pagination' => ['pageSize' => 10, 'pageParam' => 'tpl-page'],
                    'sort'       => ['sortParam' => 'tpl-sort', 'defaultOrder' => ['sent_at' => SORT_ASC]],
                ]);

                $projectsProvider = new \yii\data\ActiveDataProvider([
                    'query' => \common\models\Project::find()
                        ->innerJoin('project_employee pe', 'pe.project_id = projects.id')
                        ->where(['pe.employee_id' => $model->id]),
                    'pagination' => ['pageSize' => 10, 'pageParam' => 'proj-page'],
                    'sort'       => ['sortParam' => 'proj-sort', 'defaultOrder' => ['created_at' => SORT_DESC]],
                ]);

                $investorsProvider = new \yii\data\ActiveDataProvider([
                    'query'      => \common\models\InvestorEmployee::find()
                        ->where(['employee_id' => $model->id])
                        ->with(['investor']),
                    'pagination' => ['pageSize' => 10, 'pageParam' => 'inv-page'],
                    'sort'       => ['sortParam' => 'inv-sort', 'defaultOrder' => ['assigned_at' => SORT_DESC]],
                ]);

                $tasksProvider = new \yii\data\ActiveDataProvider([
                    'query'      => \common\models\Task::find()->where(['assigned_to' => $model->id]),
                    'pagination' => ['pageSize' => 10, 'pageParam' => 'task-page'],
                    'sort'       => ['sortParam' => 'task-sort', 'defaultOrder' => ['created_at' => SORT_DESC]],
                ]);
            }

            return Json::encode([
                'success' => true,
                'tpl'     => $this->renderAjax('view', [
                    'model'                 => $model,
                    'countries'             => $countries,
                    'isEmployee'            => $isEmployee,
                    'documentsProvider'     => $documentsProvider,
                    'sentTemplatesProvider' => $sentTemplatesProvider,
                    'projectsProvider'      => $projectsProvider,
                    'investorsProvider'     => $investorsProvider,
                    'tasksProvider'         => $tasksProvider,
                ])
            ]);
        } catch (NotFoundHttpException $e) {
            return Json::encode([
                'success' => false,
                'message' => 'User not found'
            ]);
        }
    }

    /**
     * Creates a new User model.
     * If creation is successful, the browser will be redirected to the 'view' page.
     * @return string|\yii\web\Response
     */
    public function actionCreate($role = null)
    {
        if (!Yii::$app->user->can('administrator') && !Yii::$app->user->can('super-administrator')) {
            throw new \yii\web\ForbiddenHttpException('Only administrators can create users.');
        }

        $model = new User();
        $password = Yii::$app->security->generateRandomString(8);

        $userService = new UserService();
        $availableRoles = $userService->getAvailableRolesForUser(Yii::$app->user->id);

        if ($role && !array_key_exists($role, $availableRoles)) {
            throw new \yii\web\ForbiddenHttpException('You are not allowed to create this role.');
        }

        if ($role) {
            $model->role = $role;
        }
        $administrators = User::getAdministratorsList();

        if ($this->request->isPost) {
            $submittedRole = $this->request->post('User')['role'] ?? null;
            if ($submittedRole && !array_key_exists($submittedRole, $availableRoles)) {
                $model->addError('role', 'You are not allowed to create this role.');
                return $this->render('create', [
                    'model'          => $model,
                    'administrators' => $administrators,
                    'availableRoles' => $availableRoles,
                ]);
            }
            $model->setPassword($password);
            $model->status = User::STATUS_ACTIVE;
            $model->generateAuthKey();
            $model->generateEmailVerificationToken();
            $model->created_at = time();
            $model->updated_at = time();
            if ($model->load($this->request->post()) && $model->save()) {
                $auth = Yii::$app->authManager;
                $role = $auth->getRole($model->role);
                if ($role) {
                    $auth->assign($role, $model->id);
                }

                // Employees created by admin get a Task Manager the same way as registered ones
                if ($model->role === 'employee' && !$model->task_manager_id) {
                    $userService->assignTaskManagerToEmployee((int) $model->id, (int) $model->company_id);
                }

                \common\services\ActionLogService::logEntityCreate($model, \common\models\ActionLog::ENTITY_USER);

                return $this->render('create-success', [
                    'email' => $model->email,
                    'password' => $password,
                    'model' => $model,
                ]);
            }
        } else {
            $model->loadDefaultValues();
            if ($role) {
                $model->role = $role;
            }
        }

        return $this->render('create', [
            'model' => $model,
            'administrators' => $administrators,
            'availableRoles' => $availableRoles,
        ]);
    }

    public function actionUpdate($id)
    {
        try {
            $model = $this->findModel($id);
        } catch (NotFoundHttpException $e) {
            return Json::encode([
                'success' => false,
                'message' => 'User not found'
            ]);
        }

        $administrators = User::getAdministratorsList();
        $operators      = User::getPhoneOperatorsList();
        $taskManagers   = User::getTaskManagersDropdownList();
        $isEmployee     = $model->role === 'employee';
        $userService    = new UserService();
        $availableRoles = $userService->getAvailableRolesForUser(Yii::$app->user->id);

        $existingDocuments = [];

        if ($isEmployee) {
            $existingDocuments = \common\models\UserDocument::find()
                ->where(['user_id' => $model->id])
                ->all();
        }

        $documents = !empty($existingDocuments)
            ? $existingDocuments
            : ($isEmployee ? [new \common\models\UserDocument()] : []);

        if ($this->request->isPost && $model->load($this->request->post())) {
            if (!Yii::$app->user->can('administrator') && !Yii::$app->user->can('super-administrator')) {
                $model->role = $model->getOldAttribute('role');
                $model->task_manager_id = $model->getOldAttribute('task_manager_id');
            } elseif (!array_key_exists($model->role, $availableRoles)) {
                $model->role = $model->getOldAttribute('role');
            }

            // Task manager can be only an existing task manager of the current company
            if (!array_key_exists((int) $model->task_manager_id, $taskManagers)) {
                $model->task_manager_id = $model->getOldAttribute('task_manager_id');
            }
            $oldTaskManagerId = $model->getOldAttribute('task_manager_id');

            $logData = \common\services\ActionLogService::prepareEntityUpdate(
                $model,
                \common\models\ActionLog::ENTITY_USER
            );

            $oldDocuments = [];
            $newDocuments = [];
            $deletedIds   = [];

            if ($isEmployee) {
                $oldDocuments = \common\models\UserDocument::find()
                    ->where(['user_id' => $model->id])
                    ->all();

                $newDocuments = \backend\models\MultipleModel::createMultiple(
                    \common\models\UserDocument::class,
                    $oldDocuments
                );
                \backend\models\MultipleModel::loadMultiple($newDocuments, $this->request->post());

                $deletedIds = array_diff(
                    array_map(fn($document) => $document->id, $oldDocuments),
                    array_filter(array_map(fn($document) => $document->id, $newDocuments))
                );
            }

            $transaction = Yii::$app->db->beginTransaction();

            try {
                $flag = $model->save();

                if ($flag && $isEmployee && (int) $model->task_manager_id !== (int) $oldTaskManagerId) {
                    $flag = $userService->replaceTaskManagerInChat($model, $oldTaskManagerId);
                }

                if ($flag && $isEmployee) {
                    if (!empty($deletedIds)) {
                        $documentsToDelete = \common\models\UserDocument::find()
                            ->where(['id' => $deletedIds])
                            ->all();
                        foreach ($documentsToDelete as $documentToDelete) {
                            $documentToDelete->delete();
                        }
                    }

                    foreach ($newDocuments as $index => $document) {
                        $document->user_id     = $model->id;
                        $document->uploaded_by = Yii::$app->user->id;
                        $document->file        = \yii\web\UploadedFile::getInstance($document, "[{$index}]file");

                        if ($document->file) {
                            if ($document->upload()) {
                                if (!$document->save(false)) {
                                    $flag = false;
                                    break;
                                }
                            } else {
                                $flag = false;
                                break;
                            }
                        } elseif (!$document->isNewRecord) {
                            $document->save(false);
                        }
                    }
                }

                if ($flag) {
                    $auth = Yii::$app->authManager;
                    $role = $auth->getRole($model->role);
                    if ($role) {
                        $auth->revokeAll($model->id);
                        $auth->assign($role, $model->id);
                    }

                    \common\services\ActionLogService::commitEntityUpdate($logData);
                    $transaction->commit();

                    return Json::encode([
                        'success' => true,
                        'message' => 'User updated successfully'
                    ]);
                }

                $transaction->rollBack();

                return Json::encode([
                    'success' => false,
                    'tpl'     => $this->renderAjax('_form_update_ajax', [
                        'model'          => $model,
                        'administrators' => $administrators,
                        'operators'      => $operators,
                        'taskManagers'   => $taskManagers,
                        'documents'      => !empty($newDocuments) ? $newDocuments : $documents,
                        'isEmployee'     => $isEmployee,
                        'availableRoles' => $availableRoles,
                    ])
                ]);

            } catch (\Exception $e) {
                $transaction->rollBack();
                return Json::encode([
                    'success' => false,
                    'message' => 'Error: ' . $e->getMessage(),
                ]);
            }
        }

        return Json::encode([
            'success' => true,
            'tpl'     => $this->renderAjax('_form_update_ajax', [
                'model'          => $model,
                'administrators' => $administrators,
                'operators'      => $operators,
                'taskManagers'   => $taskManagers,
                'documents'      => $documents,
                'isEmployee'     => $isEmployee,
                'availableRoles' => $availableRoles,
            ])
        ]);
    }

    /**
     * Deletes an existing User model.
     * If deletion is successful, the browser will be redirected to the 'index' page.
     * @param int $id ID
     * @return \yii\web\Response
     * @throws NotFoundHttpException if the model cannot be found
     */
    public function actionDelete($id)
    {
        if ( !Yii::$app->user->can('super-administrator')) {
            throw new \yii\web\ForbiddenHttpException('Only administrators can delete users.');
        }
        $model = $this->findModel($id);
        \common\services\ActionLogService::logEntityDelete($model, \common\models\ActionLog::ENTITY_USER);
        $model->delete();

        return $this->redirect(['index']);
    }

    /**
     * Finds the User model based on its primary key value.
     * If the model is not found, a 404 HTTP exception will be thrown.
     * @param int $id ID
     * @return User the loaded model
     * @throws NotFoundHttpException if the model cannot be found
     */
    protected function findModel($id)
    {
        if (($model = User::findOne(['id' => $id])) !== null) {
            $this->ensureTaskManagerHasAccessToEmployee($model);
            return $model;
        }

        throw new NotFoundHttpException('The requested page does not exist.');
    }

    /**
     * Task manager can work only with employees assigned to him
     * @param User $model
     * @throws \yii\web\ForbiddenHttpException
     */
    protected function ensureTaskManagerHasAccessToEmployee(User $model)
    {
        $currentUserRoles = array_keys(Yii::$app->authManager->getRolesByUser(Yii::$app->user->id));

        if (!in_array('email-task-operator', $currentUserRoles, true)) {
            return;
        }

        if ($model->role === 'employee' && (int) $model->task_manager_id !== (int) Yii::$app->user->id) {
            throw new \yii\web\ForbiddenHttpException('This employee is assigned to another task manager.');
        }
    }

    public function actionAjaxValidation($id) {
        $model = $this->findModel($id);

        if (Yii::$app->request->isAjax && $model->load(Yii::$app->request->post())) {
            Yii::$app->response->format = Response::FORMAT_JSON;
            return ActiveForm::validate($model);
        }

        throw new NotFoundHttpException('The requested page does not exist.');
    }

    /**
     * Get list of employees (workers) for assignment/selection
     * @return array JSON response
     */
    public function actionGetWorkers()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $query = isset($_GET['q']) ? $_GET['q'] : '';

        $currentUserRoles = array_keys(Yii::$app->authManager->getRolesByUser(Yii::$app->user->id));
        $taskManagerId    = in_array('email-task-operator', $currentUserRoles, true) ? Yii::$app->user->id : null;

        $employees = User::find()
            ->innerJoin('auth_assignment', 'auth_assignment.user_id = user.id')
            ->where(['auth_assignment.item_name' => 'employee'])
            // ->andWhere(['user.status' => User::STATUS_ACTIVE])
            ->andFilterWhere(['user.task_manager_id' => $taskManagerId])
            ->andFilterWhere(['like', "CONCAT(user.first_name, ' ', user.last_name)", $query])
            ->limit(20)
            ->all();

        $results = [];
        foreach ($employees as $employee) {
            $results[] = [
                'id' => $employee->id,
                'name' => $employee->getFullName(),
                'email' => $employee->email,
            ];
        }

        return $results;
    }

    /**
     *
     */
    public function actionChangePassword($id)
    {
        if (!Yii::$app->user->can('super-administrator')) {
            Yii::$app->getResponse()->setStatusCode(403);
            throw new NotFoundHttpException();
        }

        try {
            $user = $this->findModel($id);
        } catch (NotFoundHttpException $e) {
            return Json::encode([
                'success' => false,
                'message' => 'User not found.'
            ]);
        }

        $model = new ChangePasswordForm();
        $model->setUser($user);

        if ($this->request->isPost) {
            if ($model->load($this->request->post()) && $model->changePassword()) {
                return Json::encode([
                    'success' => true,
                    'message' => 'Password changed successfully.'
                ]);
            }

            return Json::encode([
                'success' => false,
                'tpl' => $this->renderAjax('change-password', [
                    'model' => $model,
                ])
            ]);
        }

        return Json::encode([
            'success' => true,
            'tpl' => $this->renderAjax('change-password', [
                'model' => $model,
            ])
        ]);
    }

  /*  public function actionViewContractPdf($id)
    {
        $user = User::findOne($id);

        if (!$user->contract_pdf_path || !file_exists(Yii::getAlias('@webroot/uploads/') . $user->contract_pdf_path)) {
            throw new NotFoundHttpException('Contract PDF not found.');
        }

        $filePath = Yii::getAlias('@webroot/uploads/') . $user->contract_pdf_path;

        return Yii::$app->response->sendFile($filePath, 'contract.pdf', [
            'mimeType' => 'application/pdf',
            'inline' => true
        ]);
    }*/

    /**
     * Get list of users (excluding employees) for chat
     * @return array JSON response
     */
    public function actionGetUsers()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $query = Yii::$app->request->get('q', ''); 
        $currentUser = Yii::$app->user->identity;

        if (!$currentUser) {
            return [
                'success' => false,
                'message' => 'User not authenticated'
            ];
        }

        try {
            $userQuery = User::find()
                ->alias('u')
                ->leftJoin('auth_assignment aa', 'aa.user_id = u.id')
                ->where(['u.status' => User::STATUS_ACTIVE])
                ->andWhere(['!=', 'u.id', $currentUser->id])
                ->andWhere([
                    'or',
                    ['aa.item_name' => null],
                    ['!=', 'aa.item_name', 'employee']
                ])
                ->select(['u.id', 'u.first_name', 'u.last_name', 'u.email']);

            if (!empty($query)) {
                $userQuery->andWhere([
                    'or',
                    ['like', 'u.first_name', $query],
                    ['like', 'u.last_name', $query],
                    ['like', "CONCAT(u.first_name, ' ', u.last_name)", $query]
                ]);
            }

            $users = $userQuery
                ->orderBy(['u.first_name' => SORT_ASC, 'u.last_name' => SORT_ASC])
                ->limit(30)
                ->asArray()
                ->all();

            return [
                'success' => true,
                'users' => $users
            ];

        } catch (\Exception $e) {
            Yii::error('Failed to get users list: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Failed to load users'
            ];
        }
    }

    /**
     * Assign investors to selected employees.
     */
    public function actionAssignInvestors()
    {
        if (!Yii::$app->request->isAjax) {
            throw new NotFoundHttpException('Invalid request.');
        }

        if (Yii::$app->request->isPost) {
            $employeeIds = (array) Yii::$app->request->post('employee_ids', []);
            $investorIds = (array) Yii::$app->request->post('investor_ids', []);

            if (empty($employeeIds) || empty($investorIds)) {
                return Json::encode([
                    'success' => false,
                    'message' => 'Please select employees and investors.',
                ]);
            }

            $transaction = Yii::$app->db->beginTransaction();
            try {
                foreach ($employeeIds as $employeeId) {
                    foreach ($investorIds as $investorId) {
                        $existingAssignment = \common\models\InvestorEmployee::findOne([
                            'investor_id' => $investorId,
                            'employee_id' => $employeeId,
                        ]);

                        if (!$existingAssignment) {
                            $investorEmployee = new \common\models\InvestorEmployee();
                            $investorEmployee->investor_id = $investorId;
                            $investorEmployee->employee_id = $employeeId;
                            $investorEmployee->assigned_by = Yii::$app->user->id;
                            $investorEmployee->assigned_at = time();
                            $investorEmployee->save();
                        }
                    }
                }

                $transaction->commit();

                return Json::encode([
                    'success' => true,
                    'message' => 'Investors assigned successfully!',
                ]);
            } catch (\Exception $e) {
                $transaction->rollBack();
                return Json::encode([
                    'success' => false,
                    'message' => 'Failed to assign investors: ' . $e->getMessage(),
                ]);
            }
        }

        return Json::encode([
            'success' => true,
            'tpl' => $this->renderAjax('_assign_investors_form', [
                'investorsList' => \common\models\Investor::getInvestorsDropdownList(),
            ])
        ]);
    }

    /**
     * Create new project with pre-assigned employee.
     */
    public function actionAddProject($id)
    {
        if (!Yii::$app->request->isAjax) {
            throw new NotFoundHttpException('Invalid request.');
        }

        $employee = $this->findModel($id);
        $project = new \common\models\Project();
        $project->created_by = Yii::$app->user->id;

        if (Yii::$app->request->isPost && $project->load(Yii::$app->request->post())) {
            // Creator is controlled by server only
            $project->created_by = Yii::$app->user->id;

            $transaction = Yii::$app->db->beginTransaction();
            try {
                if ($project->save()) {
                    $projectEmployee = new \common\models\ProjectEmployee();
                    $projectEmployee->project_id  = $project->id;
                    $projectEmployee->employee_id = $id;
                    $projectEmployee->assigned_by = Yii::$app->user->id;
                    $projectEmployee->assigned_at = time();

                    if ($projectEmployee->save()) {
                        $transaction->commit();

                        \common\services\ActionLogService::logEntityCreate($project, \common\models\ActionLog::ENTITY_PROJECT);
                        \common\services\ActionLogService::log(
                            \common\models\ActionLog::ENTITY_PROJECT,
                            $project->id,
                            'assign_employee',
                            null,
                            ['employee_ids' => [(int) $id]]
                        );

                        return Json::encode([
                            'success' => true,
                            'message' => 'Project created successfully!',
                        ]);
                    }
                }

                $transaction->rollBack();

            } catch (\Exception $e) {
                $transaction->rollBack();
                return Json::encode([
                    'success' => false,
                    'message' => 'Error: ' . $e->getMessage(),
                ]);
            }

            return Json::encode([
                'success' => false,
                'message' => 'Failed to create project.',
                'tpl' => $this->renderAjax('_add_project_form', [
                    'project'  => $project,
                    'employee' => $employee,
                ])
            ]);
        }

        return Json::encode([
            'success' => true,
            'tpl' => $this->renderAjax('_add_project_form', [
                'project'  => $project,
                'employee' => $employee,
            ])
        ]);
    }

    /**
     * Search projects for Select2 in add project modal.
     * @return array JSON response
     */
    public function actionSearchProjects()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $q = trim(Yii::$app->request->get('q', ''));

        $query = \common\models\Project::find()
            ->with(['projectEmployees'])
            ->orderBy(['created_at' => SORT_DESC])
            ->limit(20);

        if ($q !== '') {
            $query->andWhere(['like', 'name', $q]);
        }

        $results = [];
        foreach ($query->all() as $project) {
            $results[] = [
                'id'              => $project->id,
                'text'            => $project->name,
                'status_name'     => $project->getStatusName(),
                'employees_count' => count($project->projectEmployees),
            ];
        }

        return ['results' => $results];
    }

    /**
     * Get project data for preview in assign existing tab.
     * @param int $id Project ID
     * @return array JSON response
     */
    public function actionGetProjectData($id)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $project = \common\models\Project::find()
            ->andWhere(['id' => (int) $id])
            ->with(['employees', 'documents'])
            ->one();

        if (!$project) {
            return [
                'success' => false,
                'message' => 'Project not found.',
            ];
        }

        $employees = [];
        foreach ($project->employees as $projectEmployee) {
            $employees[] = [
                'id'   => $projectEmployee->id,
                'name' => trim($projectEmployee->first_name . ' ' . $projectEmployee->last_name),
            ];
        }

        $documents = [];
        foreach ($project->documents as $document) {
            $documents[] = [
                'id'   => $document->id,
                'name' => $document->getFileName(),
                'url'  => $document->getUrl(),
                'type' => $document->getPreviewType(),
            ];
        }

        $isClosed = in_array((int) $project->status, [
            \common\models\Project::STATUS_COMPLETED,
            \common\models\Project::STATUS_CANCELLED,
        ], true);

        return [
            'success' => true,
            'project' => [
                'id'          => $project->id,
                'name'        => $project->name,
                'type_name'   => $project->type ? $project->getTypeName() : null,
                'status_name' => $project->status ? $project->getStatusName() : null,
                'is_closed'   => $isClosed,
                'net_worth'   => $project->net_worth,
                'roi'         => $project->roi,
                'comment'     => $project->comment,
            ],
            'employees' => $employees,
            'documents' => $documents,
        ];
    }

    /**
     * Assign existing project to employee. Other assigned employees are kept.
     * @param int $id Employee ID
     * @return string JSON response
     */
    public function actionAssignExistingProject($id)
    {
        if (!Yii::$app->request->isAjax) {
            throw new NotFoundHttpException('Invalid request.');
        }

        $employee  = $this->findModel($id);
        $projectId = (int) Yii::$app->request->post('project_id');
        $project   = $projectId
            ? \common\models\Project::find()->andWhere(['id' => $projectId])->one()
            : null;

        if (!$project) {
            return Json::encode([
                'success' => false,
                'message' => 'Project not found.',
            ]);
        }

        $oldEmployeeIds = \common\models\ProjectEmployee::find()
            ->select('employee_id')
            ->where(['project_id' => $project->id])
            ->column();

        if (in_array((int) $employee->id, array_map('intval', $oldEmployeeIds), true)) {
            return Json::encode([
                'success' => false,
                'message' => 'Project is already assigned to this employee.',
            ]);
        }

        $projectEmployee = new \common\models\ProjectEmployee();
        $projectEmployee->project_id  = $project->id;
        $projectEmployee->employee_id = $employee->id;
        $projectEmployee->assigned_by = Yii::$app->user->id;
        $projectEmployee->assigned_at = time();

        if ($projectEmployee->save()) {
            \common\services\ActionLogService::log(
                \common\models\ActionLog::ENTITY_PROJECT,
                $project->id,
                'assign_employee',
                ['employee_ids' => $oldEmployeeIds],
                ['employee_ids' => array_merge($oldEmployeeIds, [$employee->id])]
            );

            return Json::encode([
                'success' => true,
                'message' => 'Project assigned successfully!',
            ]);
        }

        return Json::encode([
            'success' => false,
            'message' => 'Failed to assign project: ' . implode(', ', $projectEmployee->getFirstErrors()),
        ]);
    }

    /**
     * Create new task with pre-assigned employee.
     * Supports cloning: fields are prefilled on the client, selected source documents are copied physically.
     */
    public function actionAddTask($id)
    {
        if (!Yii::$app->request->isAjax) {
            throw new NotFoundHttpException('Invalid request.');
        }

        $employee = $this->findModel($id);
        $task = new \common\models\Task();
        $task->assigned_to = $id;
        $task->created_by = Yii::$app->user->id;

        $documents         = [new \common\models\TasksDocuments()];
        $sourceTask        = null;
        $sourceDocumentIds = [];

        if (Yii::$app->request->isPost && $task->load(Yii::$app->request->post())) {
            // Assignee is controlled by server only
            $task->assigned_to = $id;
            $task->is_template = \common\models\Task::IS_NOT_TEMPLATE;

            $documents = \backend\models\MultipleModel::createMultiple(\common\models\TasksDocuments::class);
            \backend\models\MultipleModel::loadMultiple($documents, Yii::$app->request->post());

            $sourceTaskId      = (int) Yii::$app->request->post('source_task_id');
            if ($sourceTaskId) {
                $sourceTask        = \common\models\Task::findVisible($sourceTaskId, \common\models\Task::IS_TEMPLATE);
                $sourceDocumentIds = array_filter(array_map('intval', (array) Yii::$app->request->post('source_document_ids', [])));
            }

            // Physical files created during this request, removed on rollback
            $createdFilePaths = [];

            $transaction = Yii::$app->db->beginTransaction();
            try {
                $flag = $task->save();

                if ($flag) {
                    foreach ($documents as $index => $document) {
                        $document->task_id = $task->id;
                        $document->file = \yii\web\UploadedFile::getInstance($document, "[{$index}]file");

                        if ($document->file) {
                            if ($document->upload()) {
                                $createdFilePaths[] = $document->path;

                                if (!$document->save(false)) {
                                    $flag = false;
                                    break;
                                }
                            } else {
                                $flag = false;
                                break;
                            }
                        }
                    }
                }

                // Copy selected documents from source task (clone mode)
                if ($flag && $sourceTask) {
                    $flag = $task->copyDocumentsFrom($sourceTask, $sourceDocumentIds, $createdFilePaths);
                }

                if ($flag) {
                    $transaction->commit();

                    \common\services\ActionLogService::logEntityCreate($task, \common\models\ActionLog::ENTITY_TASK);

                    if ($sourceTask) {
                        \common\services\ActionLogService::log(
                            \common\models\ActionLog::ENTITY_TASK,
                            $task->id,
                            'clone',
                            null,
                            ['source_task_id' => $sourceTask->id]
                        );
                    }

                    return Json::encode([
                        'success' => true,
                        'message' => 'Task created successfully!',
                    ]);
                }

                $transaction->rollBack();

                foreach ($createdFilePaths as $createdFilePath) {
                    \common\models\TasksDocuments::deleteFile($createdFilePath);
                }

                return Json::encode([
                    'success' => false,
                    'message' => 'Failed to create task.',
                    'tpl' => $this->renderAjax('_add_task_form', [
                        'task'              => $task,
                        'employee'          => $employee,
                        'documents'         => $documents,
                        'sourceTask'        => $sourceTask,
                        'sourceDocumentIds' => $sourceDocumentIds,
                    ])
                ]);

            } catch (\Exception $e) {
                $transaction->rollBack();

                foreach ($createdFilePaths as $createdFilePath) {
                    \common\models\TasksDocuments::deleteFile($createdFilePath);
                }

                return Json::encode([
                    'success' => false,
                    'message' => 'Error: ' . $e->getMessage(),
                ]);
            }
        }

        return Json::encode([
            'success' => true,
            'tpl' => $this->renderAjax('_add_task_form', [
                'task'              => $task,
                'employee'          => $employee,
                'documents'         => $documents,
                'sourceTask'        => $sourceTask,
                'sourceDocumentIds' => $sourceDocumentIds,
            ])
        ]);
    }





    /**
     * Reassign existing task to employee. Previous assignee is unlinked.
     * @param int $id Employee ID
     * @return string JSON response
     */
    public function actionAssignExistingTask($id)
    {
        if (!Yii::$app->request->isAjax) {
            throw new NotFoundHttpException('Invalid request.');
        }

        $employee = $this->findModel($id);
        $task     = \common\models\Task::findVisible(Yii::$app->request->post('task_id'), \common\models\Task::IS_NOT_TEMPLATE);

        if (!$task) {
            return Json::encode([
                'success' => false,
                'message' => 'Task not found.',
            ]);
        }

        if ((int) $task->assigned_to === (int) $employee->id) {
            return Json::encode([
                'success' => false,
                'message' => 'Task is already assigned to this employee.',
            ]);
        }

        $task->assigned_to = $employee->id;

        $status = Yii::$app->request->post('status');
        if ($status !== null && $status !== '') {
            $task->status = (int) $status;
        }

        $logData = \common\services\ActionLogService::prepareEntityUpdate(
            $task,
            \common\models\ActionLog::ENTITY_TASK
        );

        if ($task->save()) {
            \common\services\ActionLogService::commitEntityUpdate($logData);

            return Json::encode([
                'success' => true,
                'message' => 'Task assigned successfully!',
            ]);
        }

        return Json::encode([
            'success' => false,
            'message' => 'Failed to assign task: ' . implode(', ', $task->getFirstErrors()),
        ]);
    }

    /**
     * Show send template form for employee.
     */
    public function actionSendTemplate($id)
    {
        if (!Yii::$app->request->isAjax) {
            throw new NotFoundHttpException('Invalid request.');
        }

        $employee = $this->findModel($id);

        if (Yii::$app->request->isPost) {
            $templateId = Yii::$app->request->post('template_id');
            $template   = \common\models\Template::findOne($templateId);

            if (!$template) {
                return Json::encode(['success' => false, 'message' => 'Template not found']);
            }

            $service = new \common\services\TemplateSendService();
            $result  = $service->send($template, $id, Yii::$app->user->id);

            return Json::encode($result);
        }

        $templatesList = \yii\helpers\ArrayHelper::map(
            \common\models\Template::find()->orderBy('title ASC')->all(),
            'id',
            function($template) {
                return '[' . $template->getCategoryName() . '] ' . $template->title;
            }
        );

        return Json::encode([
            'success' => true,
            'tpl' => $this->renderAjax('_send_template_form', [
                'employee'          => $employee,
                'templatesList'     => $templatesList,
                'sendAsTaskManager' => (new UserService())->getSendAsTaskManager($employee),
            ])
        ]);
    }

    /**
     * Archive page — shows deleted users by role tabs.
     */
    public function actionArchive()
    {
        $userService = new UserService();
        $tabsData = $userService->getTabsDataForArchive();
        $countries = \common\models\User::getCountries();

        return $this->render('archive', [
            'tabsData' => $tabsData,
            'countries' => $countries,
        ]);
    }

    /**
     * Remove employer — save snapshot, detach from entities, set status deleted.
     */
    public function actionRemoveEmployer()
    {
        if (!Yii::$app->request->isAjax) {
            throw new NotFoundHttpException('Invalid request.');
        }

        if (!Yii::$app->user->can('deleteUser')) {
            return Json::encode([
                'success' => false,
                'message' => 'Access denied.',
            ]);
        }

        $id = Yii::$app->request->post('id');

        $employee = $this->findModel($id);

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $userRole = Yii::$app->authManager->getRolesByUser($id);
            $userRoleKey = key($userRole);

            if ($userRoleKey === 'employee') {
                $projectIds = \common\models\ProjectEmployee::find()
                    ->select('project_id')
                    ->where(['employee_id' => $id])
                    ->column();

                $investorIds = \common\models\InvestorEmployee::find()
                    ->select('investor_id')
                    ->where(['employee_id' => $id])
                    ->column();

                $snapshot = new \common\models\UserArchiveSnapshot();
                $snapshot->user_id = $id;
                $snapshot->setSnapshotData([
                    'projects'  => $projectIds,
                    'investors' => $investorIds,
                ]);
                $snapshot->archived_by = Yii::$app->user->id;
                $snapshot->archived_at = time();

                if (!$snapshot->save()) {
                    $transaction->rollBack();
                    return Json::encode([
                        'success' => false,
                        'message' => 'Failed to save snapshot.',
                    ]);
                }

                \common\models\ProjectEmployee::deleteAll(['employee_id' => $id]);
                \common\models\InvestorEmployee::deleteAll(['employee_id' => $id]);
            }

            $employee->status = User::STATUS_DELETED;

            if (!$employee->save(false)) {
                $transaction->rollBack();
                return Json::encode([
                    'success' => false,
                    'message' => 'Failed to archive user.',
                ]);
            }

            $transaction->commit();

            \common\services\ActionLogService::log(
                \common\models\ActionLog::ENTITY_USER,
                $id,
                'archive',
                null,
                ['status' => User::STATUS_DELETED]
            );

            return Json::encode([
                'success' => true,
                'message' => 'User archived successfully.',
            ]);

        } catch (\Exception $e) {
            $transaction->rollBack();
            return Json::encode([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Restore employer — restore from snapshot, reattach to entities, set status active.
     */
    public function actionRestoreEmployer()
    {
        if (!Yii::$app->request->isAjax) {
            throw new NotFoundHttpException('Invalid request.');
        }

        if (!Yii::$app->user->can('deleteUser')) {
            return Json::encode([
                'success' => false,
                'message' => 'Access denied.',
            ]);
        }

        $id = Yii::$app->request->post('id');

        $employee = $this->findModel($id);

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $snapshot = \common\models\UserArchiveSnapshot::findOne(['user_id' => $id]);

            if ($snapshot) {
                $projectIds  = $snapshot->getProjectIds();
                $investorIds = $snapshot->getInvestorIds();
                $skippedProjects = [];

                foreach ($projectIds as $projectId) {
                    $project = \common\models\Project::findOne($projectId);

                    if (!$project) {
                        continue;
                    }

                    $isActiveStatus = in_array($project->status, [
                        \common\models\Project::STATUS_ACTIVE,
                        \common\models\Project::STATUS_PLANNING,
                    ]);

                    if ($isActiveStatus) {
                        $existingAssignment = \common\models\ProjectEmployee::findOne([
                            'project_id'  => $projectId,
                            'employee_id' => $id,
                        ]);

                        if (!$existingAssignment) {
                            $projectEmployee = new \common\models\ProjectEmployee();
                            $projectEmployee->project_id  = $projectId;
                            $projectEmployee->employee_id = $id;
                            $projectEmployee->assigned_by = Yii::$app->user->id;
                            $projectEmployee->assigned_at = time();
                            $projectEmployee->save();
                        }
                    } else {
                        $skippedProjects[] = $project->name . ' (closed)';
                    }
                }

                foreach ($investorIds as $investorId) {
                    $existingAssignment = \common\models\InvestorEmployee::findOne([
                        'investor_id' => $investorId,
                        'employee_id' => $id,
                    ]);

                    if (!$existingAssignment) {
                        $investorEmployee = new \common\models\InvestorEmployee();
                        $investorEmployee->investor_id = $investorId;
                        $investorEmployee->employee_id = $id;
                        $investorEmployee->assigned_by = Yii::$app->user->id;
                        $investorEmployee->assigned_at = time();
                        $investorEmployee->save();
                    }
                }

                $snapshot->delete();
            }

            $employee->status = User::STATUS_ACTIVE;

            if (!$employee->save(false)) {
                $transaction->rollBack();
                return Json::encode([
                    'success' => false,
                    'message' => 'Failed to restore user.',
                ]);
            }

            $transaction->commit();

            \common\services\ActionLogService::log(
                \common\models\ActionLog::ENTITY_USER,
                $id,
                'restore',
                null,
                ['status' => User::STATUS_ACTIVE]
            );

            $message = 'User restored successfully.';

            if (!empty($skippedProjects)) {
                $message .= ' Projects not restored: ' . implode(', ', $skippedProjects) . '.';
            }

            return Json::encode([
                'success' => true,
                'message' => $message,
            ]);

        } catch (\Exception $e) {
            $transaction->rollBack();
            return Json::encode([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * View employee card for call center (read-only + status change + comments)
     * @param int $id
     * @return string JSON response
     */
    public function actionForCallCenterView($id)
    {
        $model = $this->findModel($id);

        $newComment = new UserComments();
        $newComment->user_id      = $model->id;
        $newComment->commented_by = Yii::$app->user->id;

        $userComments = UserComments::find()
            ->where([
                'user_id'      => $model->id,
                'commented_by' => Yii::$app->user->id,
            ])
            ->orderBy(['created_at' => SORT_DESC])
            ->all();

        $renderView = function() use ($model, &$newComment, &$userComments) {
            return $this->renderAjax('_call_center_view', [
                'model'        => $model,
                'newComment'   => $newComment,
                'userComments' => $userComments,
            ]);
        };

        if (Yii::$app->request->isPost) {
            $action = Yii::$app->request->post('action');

            switch ($action) {
                case 'add':
                    $comment = trim(Yii::$app->request->post('comment', ''));
                    if (!empty($comment)) {
                        $newComment->comment = $comment;
                        if ($newComment->save()) {
                            $newComment   = new UserComments([
                                'user_id'      => $model->id,
                                'commented_by' => Yii::$app->user->id,
                            ]);
                            $userComments = UserComments::find()
                                ->where([
                                    'user_id'      => $model->id,
                                    'commented_by' => Yii::$app->user->id,
                                ])
                                ->orderBy(['created_at' => SORT_DESC])
                                ->all();

                            return Json::encode([
                                'success' => true,
                                'message' => 'Comment added successfully',
                                'tpl'     => $renderView(),
                            ]);
                        }
                    }
                    break;

                case 'update':
                    $commentId = Yii::$app->request->post('comment_id');
                    $comment   = trim(Yii::$app->request->post('comment', ''));

                    $commentModel = UserComments::findOne([
                        'id'           => $commentId,
                        'commented_by' => Yii::$app->user->id,
                    ]);

                    if ($commentModel && !empty($comment)) {
                        $commentModel->comment = $comment;
                        if ($commentModel->save()) {
                            $userComments = UserComments::find()
                                ->where([
                                    'user_id'      => $model->id,
                                    'commented_by' => Yii::$app->user->id,
                                ])
                                ->orderBy(['created_at' => SORT_DESC])
                                ->all();

                            return Json::encode([
                                'success' => true,
                                'message' => 'Comment updated successfully',
                                'tpl'     => $renderView(),
                            ]);
                        }
                    }
                    break;

                case 'delete':
                    $commentId = Yii::$app->request->post('comment_id');

                    $commentModel = UserComments::findOne([
                        'id'           => $commentId,
                        'commented_by' => Yii::$app->user->id,
                    ]);

                    if ($commentModel && $commentModel->delete()) {
                        $userComments = UserComments::find()
                            ->where([
                                'user_id'      => $model->id,
                                'commented_by' => Yii::$app->user->id,
                            ])
                            ->orderBy(['created_at' => SORT_DESC])
                            ->all();

                        return Json::encode([
                            'success' => true,
                            'message' => 'Comment deleted successfully',
                            'tpl'     => $renderView(),
                        ]);
                    }
                    break;
            }

            return Json::encode([
                'success' => false,
                'message' => 'Operation failed',
                'tpl'     => $renderView(),
            ]);
        }

        return Json::encode([
            'success' => true,
            'tpl'     => $renderView(),
        ]);
    }

    /**
     * Change employee substatus
     * @return string JSON response
     */
    public function actionChangeStatus()
    {
        if (!Yii::$app->request->isPost) {
            return Json::encode([
                'success' => false,
                'message' => 'Invalid request method'
            ]);
        }

        $id        = Yii::$app->request->post('id');
        $newStatus = (int) Yii::$app->request->post('substatus');

        if (!$id || !$newStatus) {
            return Json::encode([
                'success' => false,
                'message' => 'Missing required parameters'
            ]);
        }

        $model = $this->findModel($id);

        if (Yii::$app->user->can('phone-operator')) {
            $allowedTransitions = $model->getAllowedStatusTransitionsForPhoneOperator();
            if (!array_key_exists($newStatus, $allowedTransitions)) {
                return Json::encode([
                    'success' => false,
                    'message' => 'Status transition not allowed'
                ]);
            }
        }

        $model->substatus = $newStatus;

        if ($model->save()) {
            \common\services\ActionLogService::log(
                \common\models\ActionLog::ENTITY_USER,
                $model->id,
                'change_status',
                null,
                ['substatus' => $newStatus]
            );

            return Json::encode([
                'success' => true,
                'message' => 'Status updated successfully'
            ]);
        }

        return Json::encode([
            'success' => false,
            'message' => 'Failed to update status: ' . implode(', ', $model->getFirstErrors())
        ]);
    }

    /**
     * Change employee status inline from the Users list (no transition chain).
     * Phone operators cannot set restricted statuses.
     * @return string JSON response
     */
    public function actionInlineChangeStatus()
    {
        if (!User::canCurrentUserChangeSubstatus()) {
            return Json::encode([
                'success' => false,
                'message' => 'Access denied'
            ]);
        }

        $id        = (int) Yii::$app->request->post('id');
        $newStatus = (int) Yii::$app->request->post('substatus');

        if (!$id || !$newStatus) {
            return Json::encode([
                'success' => false,
                'message' => 'Missing required parameters'
            ]);
        }

        try {
            $model = $this->findModel($id);
        } catch (NotFoundHttpException $e) {
            return Json::encode([
                'success' => false,
                'message' => 'User not found'
            ]);
        }

        if ($model->role !== 'employee') {
            return Json::encode([
                'success' => false,
                'message' => 'Status can be changed for employees only'
            ]);
        }

        if (!$model->canCurrentUserSetSubstatus($newStatus)) {
            return Json::encode([
                'success' => false,
                'message' => 'You are not allowed to set this status'
            ]);
        }

        $oldStatus = (int) $model->substatus;

        if ($oldStatus === $newStatus) {
            return Json::encode([
                'success' => true,
                'message' => 'Status is not changed'
            ]);
        }

        $model->substatus = $newStatus;

        // Validate and save only status-related attributes, so incomplete profiles
        if ($model->save(true, ['substatus', 'substatus_changed_at', 'updated_at'])) {
            \common\services\ActionLogService::log(
                \common\models\ActionLog::ENTITY_USER,
                $model->id,
                'change_status',
                ['substatus' => $oldStatus],
                ['substatus' => $newStatus]
            );

            return Json::encode([
                'success' => true,
                'message' => 'Status updated successfully',
            ]);
        }

        return Json::encode([
            'success' => false,
            'message' => 'Failed to update status: ' . implode(', ', $model->getFirstErrors())
        ]);
    }

    /**
     * Create new investor with pre-assigned employee.
     */
    public function actionAddInvestor($id)
    {
        if (!Yii::$app->request->isAjax) {
            throw new NotFoundHttpException('Invalid request.');
        }

        $employee = $this->findModel($id);
        $investor = new \common\models\Investor();

        if (Yii::$app->request->isPost && $investor->load(Yii::$app->request->post())) {
            $investor->created_by = Yii::$app->user->id;

            $transaction = Yii::$app->db->beginTransaction();
            try {
                if ($investor->save()) {
                    $investorEmployee = new \common\models\InvestorEmployee();
                    $investorEmployee->investor_id = $investor->id;
                    $investorEmployee->employee_id = $id;
                    $investorEmployee->assigned_by = Yii::$app->user->id;
                    $investorEmployee->assigned_at = time();

                    if ($investorEmployee->save()) {
                        $transaction->commit();

                        \common\services\ActionLogService::logEntityCreate($investor, \common\models\ActionLog::ENTITY_INVESTOR);
                        \common\services\ActionLogService::log(
                            \common\models\ActionLog::ENTITY_INVESTOR,
                            $investor->id,
                            'assign_employee',
                            null,
                            ['employee_ids' => [(int) $id]]
                        );

                        return Json::encode([
                            'success' => true,
                            'message' => 'Investor created and assigned successfully!',
                        ]);
                    }
                }

                $transaction->rollBack();

            } catch (\Exception $e) {
                $transaction->rollBack();
                return Json::encode([
                    'success' => false,
                    'message' => 'Error: ' . $e->getMessage(),
                ]);
            }

            return Json::encode([
                'success' => false,
                'message' => 'Failed to create investor.',
                'tpl' => $this->renderAjax('_add_investor_form', [
                    'investor' => $investor,
                    'employee' => $employee,
                ])
            ]);
        }

        return Json::encode([
            'success' => true,
            'tpl' => $this->renderAjax('_add_investor_form', [
                'investor' => $investor,
                'employee' => $employee,
            ])
        ]);
    }

    /**
     * Search investors for Select2 in add investor modal.
     * @return array JSON response
     */
    public function actionSearchInvestors()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $q = trim(Yii::$app->request->get('q', ''));

        $query = \common\models\Investor::find()
            ->with(['investorEmployees'])
            ->orderBy(['created_at' => SORT_DESC])
            ->limit(20);

        if ($q !== '') {
            $query->andWhere([
                'or',
                ['like', 'first_name', $q],
                ['like', 'last_name',  $q],
                ['like', 'email',      $q],
                ['like', "CONCAT(first_name, ' ', last_name)", $q],
            ]);
        }

        $results = [];
        foreach ($query->all() as $investor) {
            $results[] = [
                'id'              => $investor->id,
                'text'            => $investor->getFullName(),
                'email'           => $investor->email,
                'employees_count' => count($investor->investorEmployees),
            ];
        }

        return ['results' => $results];
    }

    /**
     * Get investor data for preview in assign existing tab.
     * @param int $id Investor ID
     * @return array JSON response
     */
    public function actionGetInvestorData($id)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $investor = \common\models\Investor::find()
            ->andWhere(['id' => (int) $id])
            ->with(['employees'])
            ->one();

        if (!$investor) {
            return [
                'success' => false,
                'message' => 'Investor not found.',
            ];
        }

        $employees = [];
        foreach ($investor->employees as $investorEmployee) {
            $employees[] = [
                'id'   => $investorEmployee->id,
                'name' => trim($investorEmployee->first_name . ' ' . $investorEmployee->last_name),
            ];
        }

        return [
            'success'  => true,
            'investor' => [
                'id'        => $investor->id,
                'full_name' => $investor->getFullName(),
                'email'     => $investor->email,
                'address'   => $investor->address,
                'type_name' => $investor->investor_type ? $investor->getTypeName() : null,
                'net_value' => $investor->net_value,
                'comment'   => $investor->comment,
            ],
            'employees' => $employees,
        ];
    }

    /**
     * Assign existing investor to employee. Other assigned employees are kept.
     * @param int $id Employee ID
     * @return string JSON response
     */
    public function actionAssignExistingInvestor($id)
    {
        if (!Yii::$app->request->isAjax) {
            throw new NotFoundHttpException('Invalid request.');
        }

        $employee   = $this->findModel($id);
        $investorId = (int) Yii::$app->request->post('investor_id');
        $investor   = $investorId
            ? \common\models\Investor::find()->andWhere(['id' => $investorId])->one()
            : null;

        if (!$investor) {
            return Json::encode([
                'success' => false,
                'message' => 'Investor not found.',
            ]);
        }

        $oldEmployeeIds = \common\models\InvestorEmployee::find()
            ->select('employee_id')
            ->where(['investor_id' => $investor->id])
            ->column();

        if (in_array((int) $employee->id, array_map('intval', $oldEmployeeIds), true)) {
            return Json::encode([
                'success' => false,
                'message' => 'Investor is already assigned to this employee.',
            ]);
        }

        $investorEmployee = new \common\models\InvestorEmployee();
        $investorEmployee->investor_id = $investor->id;
        $investorEmployee->employee_id = $employee->id;
        $investorEmployee->assigned_by = Yii::$app->user->id;
        $investorEmployee->assigned_at = time();

        if ($investorEmployee->save()) {
            \common\services\ActionLogService::log(
                \common\models\ActionLog::ENTITY_INVESTOR,
                $investor->id,
                'assign_employee',
                ['employee_ids' => $oldEmployeeIds],
                ['employee_ids' => array_merge($oldEmployeeIds, [$employee->id])]
            );

            return Json::encode([
                'success' => true,
                'message' => 'Investor assigned successfully!',
            ]);
        }

        return Json::encode([
            'success' => false,
            'message' => 'Failed to assign investor: ' . implode(', ', $investorEmployee->getFirstErrors()),
        ]);
    }

    public function actionQuickSearch(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $q = trim(Yii::$app->request->get('q', ''));

        if (strlen($q) < 2) {
            return ['items' => []];
        }

        $currentUserRoles = array_keys(Yii::$app->authManager->getRolesByUser(Yii::$app->user->id));
        $taskManagerId    = in_array('email-task-operator', $currentUserRoles, true) ? Yii::$app->user->id : null;

        $users = User::find()
            ->alias('u')
            ->innerJoin('auth_assignment aa', 'aa.user_id = u.id')
            ->where(['aa.item_name' => 'employee'])
            ->andWhere(['u.status' => User::STATUS_ACTIVE])
            ->andFilterWhere(['u.task_manager_id' => $taskManagerId])
            ->andWhere([
                'or',
                ['like', 'u.first_name',   $q],
                ['like', 'u.last_name',    $q],
                ['like', 'u.email',        $q],
                ['like', 'u.phone_number', $q],
                ['like', "CONCAT(u.first_name, ' ', u.last_name)", $q],
            ])
            ->select(['u.id', 'u.first_name', 'u.last_name', 'u.email', 'u.phone_number'])
            ->limit(20)
            ->asArray()
            ->all();

        $items = array_map(fn($user) => [
            'id'    => $user['id'],
            'text'  => trim($user['first_name'] . ' ' . $user['last_name']),
            'email' => $user['email'],
            'phone' => $user['phone_number'],
        ], $users);

        return ['items' => $items];
    }

    /**
     * Save new comment for an employee (each save appends a new record to history).
     * @return array JSON response
     */
    public function actionSaveComment()
    {
        $userId = (int) Yii::$app->request->post('id');
        $text   = trim(Yii::$app->request->post('text', ''));

        if (!$userId || $text === '') {
            return Json::encode(['success' => false, 'message' => 'Missing required parameters']);
        }

        try {
            $employee = $this->findModel($userId);
        } catch (NotFoundHttpException $e) {
            return Json::encode(['success' => false, 'message' => 'Employee not found']);
        }

        $comment = new UserComments();
        $comment->user_id      = $employee->id;
        $comment->commented_by = Yii::$app->user->id;
        $comment->comment      = $text;

        if ($comment->save()) {
            return Json::encode(['success' => true, 'message' => 'Comment saved', 'text' => $text]);
        }

        return Json::encode([
            'success' => false,
            'message' => 'Failed to save: ' . implode(', ', $comment->getFirstErrors()),
        ]);
    }

    /**
     * Return full template send history for an employee (for the inline modal).
     * @return array JSON response
     */
    public function actionTemplateHistory()
    {
        $userId = (int) Yii::$app->request->get('id');

        if (!$userId) {
            return Json::encode(['success' => false, 'message' => 'Missing employee ID']);
        }

        try {
            $employee = $this->findModel($userId);
        } catch (NotFoundHttpException $e) {
            return Json::encode(['success' => false, 'message' => 'Employee not found']);
        }

        $sentTemplates = \common\models\UserSentTemplate::find()
            ->where(['user_id' => $employee->id])
            ->with(['template'])
            ->orderBy(['sent_at' => SORT_DESC])
            ->all();

        return Json::encode([
            'success' => true,
            'tpl'     => $this->renderAjax('_template_history', [
                'employee'      => $employee,
                'sentTemplates' => $sentTemplates,
            ]),
        ]);
    }

}
