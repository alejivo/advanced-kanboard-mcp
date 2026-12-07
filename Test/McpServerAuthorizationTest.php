<?php

require_once __DIR__ . '/McpTestCase.php';

use Kanboard\Core\Security\Role;
use Kanboard\Model\CommentModel;
use Kanboard\Model\ProjectRoleRestrictionModel;
use Kanboard\Model\TaskModel;

class McpServerAuthorizationTest extends McpTestCase
{
    public function testResourcesListReturnsBothUris(): void
    {
        $viewerId = $this->createUser('resource-viewer');
        $response = $this->mcpRequest($viewerId, 'resources/list');

        $uris = array_column($response['result']['resources'], 'uri');
        $this->assertSame(['kanboard://projects', 'kanboard://users'], $uris);
    }

    public function testViewerCreateTaskOnVisibleProjectIsUnknown(): void
    {
        $projectId = $this->createProject('Viewer write');
        $viewerId = $this->createUser('viewer-writer');
        $this->addMember($projectId, $viewerId, Role::PROJECT_VIEWER);

        $response = $this->callTool($viewerId, 'create_task', [
            'project_id' => $projectId,
            'title' => 'Should fail',
        ]);
        $this->assertUnknownTool($response, 'create_task');
        $this->assertSame(0, (int) $this->container['db']->table(TaskModel::TABLE)->eq('project_id', $projectId)->count());
    }

    public function testViewerGetTasksOnHiddenProjectIsForbidden(): void
    {
        $hidden = $this->createProject('Hidden tasks');
        $viewerId = $this->createUser('hidden-viewer');

        $response = $this->callTool($viewerId, 'get_tasks', ['project_id' => $hidden]);
        $this->assertForbiddenTool($response);
    }

    public function testMemberCanCreateTaskAndCannotDeleteAnothers(): void
    {
        $projectId = $this->createProject('Member tasks');
        $memberId = $this->createUser('creating-member');
        $otherId = $this->createUser('other-creator');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->addMember($projectId, $otherId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['create_task', 'delete_task']);

        $created = $this->decodeToolResult($this->callTool($memberId, 'create_task', [
            'project_id' => $projectId,
            'title' => 'Mine',
        ]));
        $this->assertArrayHasKey('task_id', $created);

        $own = $this->container['taskFinderModel']->getById((int) $created['task_id']);
        $this->assertSame($memberId, (int) $own['creator_id']);

        $otherTaskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Not mine',
            'project_id' => $projectId,
            'creator_id' => $otherId,
        ]);

        $this->assertForbiddenTool($this->callTool($memberId, 'delete_task', [
            'task_id' => $otherTaskId,
        ]));

        $deleted = $this->decodeToolResult($this->callTool($memberId, 'delete_task', [
            'task_id' => (int) $created['task_id'],
        ]));
        $this->assertTrue((bool) $deleted['success']);
    }

    public function testMemberCannotCreateColumn(): void
    {
        $projectId = $this->createProject('Member columns');
        $memberId = $this->createUser('column-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);

        $this->assertUnknownTool($this->callTool($memberId, 'create_column', [
            'project_id' => $projectId,
            'title' => 'Extra',
        ]), 'create_column');
    }

    public function testManagerCanCreateColumn(): void
    {
        $projectId = $this->createProject('Manager columns');
        $managerId = $this->createUser('column-manager');
        $this->addMember($projectId, $managerId, Role::PROJECT_MANAGER);
        $this->enableEndpoints($managerId, ['create_column']);

        $created = $this->decodeToolResult($this->callTool($managerId, 'create_column', [
            'project_id' => $projectId,
            'title' => 'Review',
        ]));
        $this->assertGreaterThan(0, (int) $created['column_id']);
    }

    public function testAppUserCannotCreateProject(): void
    {
        $userId = $this->createUser('plain-app-user', Role::APP_USER);
        $this->assertUnknownTool($this->callTool($userId, 'create_project', [
            'name' => 'Not allowed',
        ]), 'create_project');
        $this->assertNull($this->container['projectModel']->getByName('Not allowed'));
    }

    public function testAppAdminAndAppManagerCanCreateProject(): void
    {
        $this->enableEndpoints($this->adminId(), ['create_project']);
        $admin = $this->decodeToolResult($this->callTool($this->adminId(), 'create_project', [
            'name' => 'Admin project',
        ]));
        $this->assertGreaterThan(0, (int) $admin['project_id']);

        $managerId = $this->createUser('app-manager-create', Role::APP_MANAGER);
        $this->enableEndpoints($managerId, ['create_project']);
        $manager = $this->decodeToolResult($this->callTool($managerId, 'create_project', [
            'name' => 'Manager project',
        ]));
        $this->assertGreaterThan(0, (int) $manager['project_id']);

        $project = $this->container['projectModel']->getById((int) $manager['project_id']);
        $this->assertSame($managerId, (int) $project['owner_id']);
        $access = new \Kanboard\Plugin\AdvancedModelContextProtocol\Core\McpAccess($this->container, $managerId);
        $this->assertContains((int) $manager['project_id'], $access->getVisibleProjectIds());
    }

    public function testGetUsersRedactsToIdUsernameName(): void
    {
        $projectId = $this->createProject('Redaction');
        $viewerId = $this->createUser('redact-viewer', Role::APP_USER, 'Viewer Name');
        $memberId = $this->createUser('redact-member', Role::APP_USER, 'Member Name');
        $this->addMember($projectId, $viewerId, Role::PROJECT_VIEWER);
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);

        $users = $this->decodeToolResult($this->callTool($viewerId, 'get_users'));
        $this->assertNotEmpty($users);

        $ids = [];
        foreach ($users as $user) {
            $this->assertSame(['id', 'username', 'name'], array_keys($user));
            $ids[] = (int) $user['id'];
        }

        $this->assertContains($viewerId, $ids);
        $this->assertContains($memberId, $ids);
        $this->assertNotContains($this->adminId(), $ids);
    }

    public function testAdminGetUsersListsActiveUsers(): void
    {
        $activeId = $this->createUser('active-listed', Role::APP_USER, 'Active Person');
        $inactiveId = $this->createUser('inactive-hidden', Role::APP_USER, 'Inactive Person');
        $this->assertTrue($this->container['userModel']->disable($inactiveId));

        $users = $this->decodeToolResult($this->callTool($this->adminId(), 'get_users'));
        $byId = [];
        foreach ($users as $user) {
            $this->assertSame(['id', 'username', 'name'], array_keys($user));
            $byId[(int) $user['id']] = $user;
        }

        $this->assertSame('admin', $byId[$this->adminId()]['username']);
        $this->assertSame('active-listed', $byId[$activeId]['username']);
        $this->assertSame('Active Person', $byId[$activeId]['name']);
        $this->assertArrayNotHasKey($inactiveId, $byId);
    }

    public function testUnknownToolIsJsonRpcError(): void
    {
        $userId = $this->createUser('unknown-tool-user');
        $this->assertUnknownTool($this->callTool($userId, 'not_a_real_tool'), 'not_a_real_tool');
    }

    public function testForbiddenToolIsAToolResultNotAJsonRpcError(): void
    {
        $projectId = $this->createProject('Forbidden shape');
        $viewerId = $this->createUser('forbidden-shape');
        $this->addMember($projectId, $viewerId, Role::PROJECT_VIEWER);

        $allowed = $this->gateway()->allowedNames($this->accessFor($viewerId));
        $posted = array_values(array_diff($allowed, ['get_tasks']));
        $this->gateway()->save($viewerId, $allowed, $posted);

        $response = $this->callTool($viewerId, 'get_tasks', [
            'project_id' => $projectId,
        ]);
        $this->assertSame('2.0', $response['jsonrpc']);
        $this->assertArrayNotHasKey('error', $response);
        $this->assertForbiddenTool($response);
    }

    public function testCommentUserIdIsTheTokenUser(): void
    {
        $projectId = $this->createProject('Comments');
        $memberId = $this->createUser('comment-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['add_task_comment']);
        $this->login($this->adminId());

        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Commented',
            'project_id' => $projectId,
            'creator_id' => $memberId,
        ]);

        $created = $this->decodeToolResult($this->callTool($memberId, 'add_task_comment', [
            'task_id' => $taskId,
            'comment' => 'From the token',
        ]));

        $comment = $this->container['db']->table(CommentModel::TABLE)->eq('id', (int) $created['comment_id'])->findOne();
        $this->assertSame($memberId, (int) $comment['user_id']);
        $this->assertNotSame($this->adminId(), (int) $comment['user_id']);
    }

    public function testSessionAdminDoesNotAuthorizeAViewerToken(): void
    {
        $visible = $this->createProject('Viewer visible');
        $hidden = $this->createProject('Viewer hidden');
        $viewerId = $this->createUser('token-viewer');
        $this->addMember($visible, $viewerId, Role::PROJECT_VIEWER);
        $this->login($this->adminId());

        $this->assertUnknownTool($this->callTool($viewerId, 'create_project', [
            'name' => 'Should not exist',
        ]), 'create_project');
        $this->assertForbiddenTool($this->callTool($viewerId, 'get_tasks', [
            'project_id' => $hidden,
        ]));
        $this->assertNull($this->container['projectModel']->getByName('Should not exist'));
    }

    public function testGetProjectsOmitsThePublicAccessToken(): void
    {
        $projectId = $this->createProject('Shared secret');
        $memberId = $this->createUser('project-reader');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->assertTrue($this->container['projectModel']->update([
            'id' => $projectId,
            'token' => 'public-secret-value',
        ]));

        $projects = $this->decodeToolResult($this->callTool($memberId, 'get_projects'));
        $this->assertNotEmpty($projects);
        foreach ($projects as $project) {
            $this->assertArrayNotHasKey('token', $project);
            $this->assertStringNotContainsString('public-secret-value', json_encode($project));
        }
    }

    public function testAppUserDoesNotReceiveManagerComments(): void
    {
        $projectId = $this->createProject('Comment board');
        $userId = $this->createUser('comment-reader', Role::APP_USER);
        $managerId = $this->createUser('comment-manager', Role::APP_MANAGER);
        $this->addMember($projectId, $userId, Role::PROJECT_VIEWER);
        $this->addMember($projectId, $managerId, Role::PROJECT_MANAGER);
        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Commented',
            'project_id' => $projectId,
            'creator_id' => $managerId,
        ]);
        $hiddenId = (int) $this->container['commentModel']->create([
            'task_id' => $taskId,
            'user_id' => $managerId,
            'comment' => 'manager only',
            'visibility' => Role::APP_MANAGER,
        ]);
        $publicId = (int) $this->container['commentModel']->create([
            'task_id' => $taskId,
            'user_id' => $managerId,
            'comment' => 'everyone',
            'visibility' => Role::APP_USER,
        ]);

        $seen = $this->decodeToolResult($this->callTool($userId, 'get_task_comments', [
            'task_id' => $taskId,
        ]));
        $ids = array_map(static function ($row) {
            return (int) $row['id'];
        }, $seen);
        $this->assertContains($publicId, $ids);
        $this->assertNotContains($hiddenId, $ids);

        $managerSeen = $this->decodeToolResult($this->callTool($managerId, 'get_task_comments', [
            'task_id' => $taskId,
        ]));
        $managerIds = array_map(static function ($row) {
            return (int) $row['id'];
        }, $managerSeen);
        $this->assertContains($hiddenId, $managerIds);
    }

    public function testGetTaskCommentsOmitsProfilePii(): void
    {
        $projectId = $this->createProject('Comment PII board');
        $authorId = $this->createUser('pii-author', Role::APP_USER, 'PII Author');
        $readerId = $this->createUser('pii-reader');
        $this->addMember($projectId, $authorId, Role::PROJECT_MEMBER);
        $this->addMember($projectId, $readerId, Role::PROJECT_VIEWER);

        $this->assertTrue($this->container['db']->table('users')->eq('id', $authorId)->update([
            'email' => 'pii-author@example.com',
            'avatar_path' => 'uploads/avatars/secret-face.png',
        ]));

        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Commented PII',
            'project_id' => $projectId,
            'creator_id' => $authorId,
        ]);
        $commentId = (int) $this->container['commentModel']->create([
            'task_id' => $taskId,
            'user_id' => $authorId,
            'comment' => 'visible body',
            'visibility' => Role::APP_USER,
        ]);

        $raw = $this->container['commentModel']->getAll($taskId);
        $this->assertSame('pii-author@example.com', $raw[0]['email']);
        $this->assertSame('uploads/avatars/secret-face.png', $raw[0]['avatar_path']);

        $seen = $this->decodeToolResult($this->callTool($readerId, 'get_task_comments', [
            'task_id' => $taskId,
        ]));
        $this->assertCount(1, $seen);
        $this->assertSame($commentId, (int) $seen[0]['id']);
        $this->assertSame($taskId, (int) $seen[0]['task_id']);
        $this->assertSame($authorId, (int) $seen[0]['user_id']);
        $this->assertSame('pii-author', $seen[0]['username']);
        $this->assertSame('PII Author', $seen[0]['name']);
        $this->assertSame('visible body', $seen[0]['comment']);
        $this->assertArrayNotHasKey('email', $seen[0]);
        $this->assertArrayNotHasKey('avatar_path', $seen[0]);
        $this->assertArrayNotHasKey('password', $seen[0]);

        $encoded = json_encode($seen);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('pii-author@example.com', $encoded);
        $this->assertStringNotContainsString('secret-face.png', $encoded);

        $allowed = [
            'id',
            'task_id',
            'user_id',
            'username',
            'name',
            'comment',
            'date_creation',
            'date_modification',
            'visibility',
        ];
        sort($allowed);
        $keys = array_keys($seen[0]);
        sort($keys);
        $this->assertSame($allowed, $keys);
    }

    public function testCustomRoleCannotCreateWhenRestricted(): void
    {
        $projectId = $this->createProject('Custom role board');
        $userId = $this->createUser('custom-dev');
        $roleId = $this->container['projectRoleModel']->create($projectId, 'Developer');
        $this->assertNotFalse($roleId);
        $this->assertNotFalse($this->container['projectRoleRestrictionModel']->create(
            $projectId,
            (int) $roleId,
            ProjectRoleRestrictionModel::RULE_TASK_CREATION
        ));
        $this->addMember($projectId, $userId, 'Developer');
        $this->enableEndpoints($userId, ['create_task']);

        $this->assertForbiddenTool($this->callTool($userId, 'create_task', [
            'project_id' => $projectId,
            'title' => 'Blocked',
        ]));
    }

    public function testCustomRoleCanCreateWithoutRestriction(): void
    {
        $projectId = $this->createProject('Open custom role');
        $userId = $this->createUser('custom-writer');
        $this->assertNotFalse($this->container['projectRoleModel']->create($projectId, 'Developer'));
        $this->addMember($projectId, $userId, 'Developer');
        $this->enableEndpoints($userId, ['create_task']);

        $created = $this->decodeToolResult($this->callTool($userId, 'create_task', [
            'project_id' => $projectId,
            'title' => 'Allowed',
        ]));
        $this->assertGreaterThan(0, (int) $created['task_id']);
    }

    public function testMemberNotManagerCreatesTaskInSecondSwimlane(): void
    {
        $projectId = $this->createProject('Second swimlane create');
        $memberId = $this->createUser('swimlane-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['create_task']);

        $firstSwimlaneId = (int) $this->container['swimlaneModel']->getFirstActiveSwimlaneId($projectId);
        $secondSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Second');
        $this->assertGreaterThan(0, $secondSwimlaneId);
        $this->assertNotSame($firstSwimlaneId, $secondSwimlaneId);

        $created = $this->decodeToolResult($this->callTool($memberId, 'create_task', [
            'project_id' => $projectId,
            'title' => 'In the second lane',
            'swimlane_id' => $secondSwimlaneId,
        ]));
        $this->assertGreaterThan(0, (int) $created['task_id']);

        $task = $this->container['taskFinderModel']->getById((int) $created['task_id']);
        $this->assertSame($secondSwimlaneId, (int) $task['swimlane_id']);
        $this->assertNotSame($firstSwimlaneId, (int) $task['swimlane_id']);
    }

    public function testCreateTaskWithoutSwimlaneIdUsesFirstActiveSwimlane(): void
    {
        $projectId = $this->createProject('Default swimlane create');
        $memberId = $this->createUser('default-lane-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['create_task']);

        $firstSwimlaneId = (int) $this->container['swimlaneModel']->getFirstActiveSwimlaneId($projectId);
        $secondSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Second');
        $this->assertNotSame($firstSwimlaneId, $secondSwimlaneId);

        $created = $this->decodeToolResult($this->callTool($memberId, 'create_task', [
            'project_id' => $projectId,
            'title' => 'No lane given',
        ]));

        $task = $this->container['taskFinderModel']->getById((int) $created['task_id']);
        $this->assertSame($firstSwimlaneId, (int) $task['swimlane_id']);
    }

    public function testCreateTaskRejectsNonPositiveSwimlaneId(): void
    {
        $projectId = $this->createProject('Invalid swimlane create');
        $memberId = $this->createUser('invalid-lane-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['create_task']);

        foreach ([0, -1, 1.5, '', 'lane'] as $swimlaneId) {
            $response = $this->callTool($memberId, 'create_task', [
                'project_id' => $projectId,
                'title' => 'Rejected',
                'swimlane_id' => $swimlaneId,
            ]);
            $this->assertArrayNotHasKey('error', $response);
            $this->assertTrue($response['result']['isError']);
            $this->assertSame(
                'Invalid arguments: swimlane_id must be a positive integer',
                $response['result']['content'][0]['text']
            );
            $this->assertSame(0, (int) $this->container['db']->table(TaskModel::TABLE)->eq('project_id', $projectId)->count());
        }
    }

    public function testCreateTaskReportsFailureWhenCreationReturnsNoId(): void
    {
        $projectId = $this->createProject('Create returns no id');
        $memberId = $this->createUser('create-fail-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['create_task']);

        unset($this->container['taskCreationModel']);
        $this->container['taskCreationModel'] = new class {
            public function create(array $values)
            {
                return 0;
            }
        };

        $response = $this->callTool($memberId, 'create_task', [
            'project_id' => $projectId,
            'title' => 'Will not exist',
        ]);
        $this->assertArrayNotHasKey('error', $response);
        $this->assertTrue($response['result']['isError']);
        $this->assertSame('Could not create task', $response['result']['content'][0]['text']);
        $this->assertSame(0, (int) $this->container['db']->table(TaskModel::TABLE)->eq('project_id', $projectId)->count());
    }

    public function testCreateTaskRejectsForeignAndUnknownSwimlane(): void
    {
        $projectId = $this->createProject('Own swimlane project');
        $otherProjectId = $this->createProject('Other swimlane project');
        $memberId = $this->createUser('foreign-lane-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->addMember($otherProjectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['create_task']);

        $foreignSwimlaneId = (int) $this->container['swimlaneModel']->getFirstActiveSwimlaneId($otherProjectId);
        $unknownSwimlaneId = 900000001;
        $this->assertEmpty($this->container['swimlaneModel']->getById($unknownSwimlaneId));

        foreach ([$foreignSwimlaneId, $unknownSwimlaneId] as $swimlaneId) {
            $this->assertForbiddenTool($this->callTool($memberId, 'create_task', [
                'project_id' => $projectId,
                'title' => 'Should not exist',
                'swimlane_id' => $swimlaneId,
            ]));
            $this->assertSame(0, (int) $this->container['db']->table(TaskModel::TABLE)->eq('project_id', $projectId)->count());
        }
    }

    public function testMoveTaskSetsSwimlaneAndOmittingItLeavesSwimlaneUnchanged(): void
    {
        $projectId = $this->createProject('Move swimlane');
        $memberId = $this->createUser('move-lane-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['move_task']);

        $firstSwimlaneId = (int) $this->container['swimlaneModel']->getFirstActiveSwimlaneId($projectId);
        $secondSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Second');
        $columns = array_values($this->container['columnModel']->getAll($projectId));
        $this->assertGreaterThanOrEqual(2, count($columns));
        $columnId = (int) $columns[0]['id'];
        $otherColumnId = (int) $columns[1]['id'];

        $movedLaneId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Change lane',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'creator_id' => $memberId,
        ]);
        $keptLaneId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Keep lane',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'creator_id' => $memberId,
        ]);

        $moved = $this->decodeToolResult($this->callTool($memberId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $movedLaneId,
            'column_id' => $columnId,
            'swimlane_id' => $secondSwimlaneId,
        ]));
        $this->assertTrue((bool) $moved['success']);
        $movedTask = $this->container['taskFinderModel']->getById($movedLaneId);
        $this->assertSame($secondSwimlaneId, (int) $movedTask['swimlane_id']);

        $kept = $this->decodeToolResult($this->callTool($memberId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $keptLaneId,
            'column_id' => $otherColumnId,
        ]));
        $this->assertTrue((bool) $kept['success']);
        $keptTask = $this->container['taskFinderModel']->getById($keptLaneId);
        $this->assertSame($firstSwimlaneId, (int) $keptTask['swimlane_id']);
        $this->assertSame($otherColumnId, (int) $keptTask['column_id']);
    }

    public function testUpdateTaskSwimlaneIdMovesTheTask(): void
    {
        $projectId = $this->createProject('Update swimlane');
        $memberId = $this->createUser('update-lane-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['update_task']);

        $secondSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Second');
        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Lane only',
            'project_id' => $projectId,
            'creator_id' => $memberId,
        ]);
        $this->assertTrue($this->container['db']->table(TaskModel::TABLE)->eq('id', $taskId)->update([
            'date_moved' => 1,
        ]));

        $updated = $this->decodeToolResult($this->callTool($memberId, 'update_task', [
            'task_id' => $taskId,
            'swimlane_id' => $secondSwimlaneId,
        ]));
        $this->assertTrue((bool) $updated['success']);

        $task = $this->container['taskFinderModel']->getById($taskId);
        $this->assertSame($secondSwimlaneId, (int) $task['swimlane_id']);
        $this->assertSame('Lane only', $task['title']);
        $this->assertGreaterThan(1, (int) $task['date_moved']);
    }

    public function testUpdateTaskMovesAClosedTaskToAnotherSwimlaneAndColumn(): void
    {
        $projectId = $this->createProject('Closed task swimlane');
        $memberId = $this->createUser('closed-lane-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['update_task']);

        $columns = array_values($this->container['columnModel']->getAll($projectId));
        $sourceColumnId = (int) $columns[0]['id'];
        $targetColumnId = (int) $columns[1]['id'];
        $secondSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Second');
        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Closed card',
            'project_id' => $projectId,
            'column_id' => $sourceColumnId,
            'creator_id' => $memberId,
        ]);
        $this->assertTrue($this->container['taskStatusModel']->close($taskId));

        $updated = $this->decodeToolResult($this->callTool($memberId, 'update_task', [
            'task_id' => $taskId,
            'column_id' => $targetColumnId,
            'swimlane_id' => $secondSwimlaneId,
        ]));
        $this->assertTrue((bool) $updated['success']);

        $task = $this->container['taskFinderModel']->getById($taskId);
        $this->assertSame(TaskModel::STATUS_CLOSED, (int) $task['is_active']);
        $this->assertSame($secondSwimlaneId, (int) $task['swimlane_id']);
        $this->assertSame($targetColumnId, (int) $task['column_id']);
    }

    public function testCreateAndMoveRejectADisabledSwimlane(): void
    {
        $projectId = $this->createProject('Disabled swimlane');
        $memberId = $this->createUser('disabled-lane-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['create_task', 'move_task']);

        $disabledSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Hidden');
        $this->assertTrue($this->container['swimlaneModel']->disable($projectId, $disabledSwimlaneId));
        $columnId = (int) $this->container['columnModel']->getFirstColumnId($projectId);

        $created = $this->callTool($memberId, 'create_task', [
            'project_id' => $projectId,
            'title' => 'Should stay off the board',
            'swimlane_id' => $disabledSwimlaneId,
        ]);
        $this->assertTrue($created['result']['isError']);
        $this->assertSame('The swimlane is disabled', $created['result']['content'][0]['text']);
        $this->assertSame(0, (int) $this->container['db']->table(TaskModel::TABLE)->eq('project_id', $projectId)->count());

        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Visible card',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'creator_id' => $memberId,
        ]);
        $before = $this->container['taskFinderModel']->getById($taskId);

        $moved = $this->callTool($memberId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $taskId,
            'column_id' => $columnId,
            'swimlane_id' => $disabledSwimlaneId,
        ]);
        $this->assertTrue($moved['result']['isError']);
        $this->assertSame('The swimlane is disabled', $moved['result']['content'][0]['text']);
        $this->assertSame($before, $this->container['taskFinderModel']->getById($taskId));
    }

    public function testUpdateTaskSameSwimlaneDoesNotChangePosition(): void
    {
        $projectId = $this->createProject('Same swimlane update');
        $memberId = $this->createUser('same-lane-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['update_task']);

        $swimlaneId = (int) $this->container['swimlaneModel']->getFirstActiveSwimlaneId($projectId);
        $columnId = (int) $this->container['columnModel']->getFirstColumnId($projectId);
        $this->container['taskCreationModel']->create([
            'title' => 'First',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'swimlane_id' => $swimlaneId,
        ]);
        $secondId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Second',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'swimlane_id' => $swimlaneId,
        ]);
        $before = $this->container['taskFinderModel']->getById($secondId);
        $this->assertSame(2, (int) $before['position']);

        $updated = $this->decodeToolResult($this->callTool($memberId, 'update_task', [
            'task_id' => $secondId,
            'title' => 'Second renamed',
            'swimlane_id' => $swimlaneId,
        ]));
        $this->assertTrue((bool) $updated['success']);

        $after = $this->container['taskFinderModel']->getById($secondId);
        $this->assertSame($swimlaneId, (int) $after['swimlane_id']);
        $this->assertSame(2, (int) $after['position']);
        $this->assertSame('Second renamed', $after['title']);
    }

    public function testUpdateTaskColumnAndSwimlaneShareOneMove(): void
    {
        $projectId = $this->createProject('Column and swimlane');
        $memberId = $this->createUser('both-move-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['update_task']);

        $firstSwimlaneId = (int) $this->container['swimlaneModel']->getFirstActiveSwimlaneId($projectId);
        $secondSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Second');
        $columns = array_values($this->container['columnModel']->getAll($projectId));
        $this->assertGreaterThanOrEqual(2, count($columns));
        $sourceColumnId = (int) $columns[0]['id'];
        $targetColumnId = (int) $columns[1]['id'];

        $movingId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Moving',
            'project_id' => $projectId,
            'column_id' => $sourceColumnId,
            'swimlane_id' => $firstSwimlaneId,
        ]);
        $stayingId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Staying',
            'project_id' => $projectId,
            'column_id' => $sourceColumnId,
            'swimlane_id' => $firstSwimlaneId,
        ]);
        $this->assertTrue($this->container['db']->table(TaskModel::TABLE)->eq('id', $movingId)->update([
            'date_moved' => 1,
        ]));

        $updated = $this->decodeToolResult($this->callTool($memberId, 'update_task', [
            'task_id' => $movingId,
            'column_id' => $targetColumnId,
            'swimlane_id' => $secondSwimlaneId,
        ]));
        $this->assertTrue((bool) $updated['success']);

        $moving = $this->container['taskFinderModel']->getById($movingId);
        $this->assertSame($secondSwimlaneId, (int) $moving['swimlane_id']);
        $this->assertSame($targetColumnId, (int) $moving['column_id']);
        $this->assertGreaterThan(1, (int) $moving['date_moved']);

        $staying = $this->container['taskFinderModel']->getById($stayingId);
        $this->assertSame($sourceColumnId, (int) $staying['column_id']);
        $this->assertSame($firstSwimlaneId, (int) $staying['swimlane_id']);
        $this->assertSame(1, (int) $staying['position']);
    }

    public function testUpdateAndMoveRejectCrossProjectSwimlane(): void
    {
        $projectId = $this->createProject('Task project');
        $otherProjectId = $this->createProject('Foreign lane project');
        $memberId = $this->createUser('cross-lane-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->addMember($otherProjectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['update_task', 'move_task']);

        $foreignSwimlaneId = (int) $this->container['swimlaneModel']->getFirstActiveSwimlaneId($otherProjectId);
        $columnId = (int) $this->container['columnModel']->getFirstColumnId($projectId);
        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Stays put',
            'project_id' => $projectId,
            'column_id' => $columnId,
            'creator_id' => $memberId,
        ]);
        $before = $this->container['taskFinderModel']->getById($taskId);

        $this->assertForbiddenTool($this->callTool($memberId, 'update_task', [
            'task_id' => $taskId,
            'swimlane_id' => $foreignSwimlaneId,
        ]));
        $this->assertForbiddenTool($this->callTool($memberId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $taskId,
            'column_id' => $columnId,
            'swimlane_id' => $foreignSwimlaneId,
        ]));

        $this->assertSame($before, $this->container['taskFinderModel']->getById($taskId));
    }

    public function testCustomRoleCannotChangeSwimlaneWhenMoveIsRestricted(): void
    {
        $projectId = $this->createProject('Restricted move board');
        $userId = $this->createUser('custom-mover');
        $roleId = $this->container['projectRoleModel']->create($projectId, 'Developer');
        $this->assertNotFalse($roleId);
        $this->assertNotFalse($this->container['projectRoleRestrictionModel']->create(
            $projectId,
            (int) $roleId,
            ProjectRoleRestrictionModel::RULE_TASK_MOVE
        ));
        $this->addMember($projectId, $userId, 'Developer');
        $this->enableEndpoints($userId, ['update_task', 'move_task']);

        $secondSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Second');
        $columnId = (int) $this->container['columnModel']->getFirstColumnId($projectId);
        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Blocked move',
            'project_id' => $projectId,
            'column_id' => $columnId,
        ]);
        $before = $this->container['taskFinderModel']->getById($taskId);

        $this->assertForbiddenTool($this->callTool($userId, 'update_task', [
            'task_id' => $taskId,
            'swimlane_id' => $secondSwimlaneId,
        ]));
        $this->assertForbiddenTool($this->callTool($userId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $taskId,
            'column_id' => $columnId,
            'swimlane_id' => $secondSwimlaneId,
        ]));

        $this->assertSame($before, $this->container['taskFinderModel']->getById($taskId));
    }

    public function testUpdateTaskColumnIdMovesTheTask(): void
    {
        $projectId = $this->createProject('Column only update');
        $memberId = $this->createUser('column-update-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['update_task']);

        $columns = $this->columnIds($projectId);
        $this->assertGreaterThanOrEqual(2, count($columns));
        $sourceColumnId = $columns[0];
        $targetColumnId = $columns[1];

        $anchorId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Stays in source',
            'project_id' => $projectId,
            'column_id' => $sourceColumnId,
        ]);
        $movingId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Moves by column',
            'project_id' => $projectId,
            'column_id' => $sourceColumnId,
        ]);
        $alreadyThereId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Already in target',
            'project_id' => $projectId,
            'column_id' => $targetColumnId,
        ]);
        $before = $this->container['taskFinderModel']->getById($movingId);
        $this->assertSame(2, (int) $before['position']);
        $this->assertTrue($this->container['db']->table(TaskModel::TABLE)->eq('id', $movingId)->update([
            'date_moved' => 1,
        ]));

        $updated = $this->decodeToolResult($this->callTool($memberId, 'update_task', [
            'task_id' => $movingId,
            'column_id' => $targetColumnId,
        ]));
        $this->assertTrue((bool) $updated['success']);

        $moving = $this->container['taskFinderModel']->getById($movingId);
        $this->assertSame($targetColumnId, (int) $moving['column_id']);
        $this->assertSame(1, (int) $moving['position']);
        $this->assertGreaterThan(1, (int) $moving['date_moved']);
        $this->assertSame('Moves by column', $moving['title']);

        $anchor = $this->container['taskFinderModel']->getById($anchorId);
        $this->assertSame($sourceColumnId, (int) $anchor['column_id']);
        $this->assertSame(1, (int) $anchor['position']);

        $alreadyThere = $this->container['taskFinderModel']->getById($alreadyThereId);
        $this->assertSame($targetColumnId, (int) $alreadyThere['column_id']);
        $this->assertSame(2, (int) $alreadyThere['position']);
    }

    public function testClosedTaskCanChangeColumnAndSwimlane(): void
    {
        $projectId = $this->createProject('Closed moves');
        $memberId = $this->createUser('closed-move-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['move_task', 'update_task']);

        $columns = $this->columnIds($projectId);
        $this->assertGreaterThanOrEqual(2, count($columns));
        $sourceColumnId = $columns[0];
        $targetColumnId = $columns[1];
        $firstSwimlaneId = (int) $this->container['swimlaneModel']->getFirstActiveSwimlaneId($projectId);
        $secondSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Second');
        $this->assertGreaterThan(0, $secondSwimlaneId);

        $columnTaskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Closed column',
            'project_id' => $projectId,
            'column_id' => $sourceColumnId,
            'swimlane_id' => $firstSwimlaneId,
        ]);
        $laneTaskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Closed lane',
            'project_id' => $projectId,
            'column_id' => $sourceColumnId,
            'swimlane_id' => $firstSwimlaneId,
        ]);
        $this->assertTrue($this->container['taskStatusModel']->close($columnTaskId));
        $this->assertTrue($this->container['taskStatusModel']->close($laneTaskId));
        $this->assertTrue($this->container['taskStatusModel']->isClosed($columnTaskId));

        $moved = $this->decodeToolResult($this->callTool($memberId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $columnTaskId,
            'column_id' => $targetColumnId,
        ]));
        $this->assertTrue((bool) $moved['success']);
        $movedTask = $this->container['taskFinderModel']->getById($columnTaskId);
        $this->assertSame($targetColumnId, (int) $movedTask['column_id']);
        $this->assertSame($firstSwimlaneId, (int) $movedTask['swimlane_id']);
        $this->assertTrue($this->container['taskStatusModel']->isClosed($columnTaskId));

        $updated = $this->decodeToolResult($this->callTool($memberId, 'update_task', [
            'task_id' => $laneTaskId,
            'swimlane_id' => $secondSwimlaneId,
        ]));
        $this->assertTrue((bool) $updated['success']);
        $updatedTask = $this->container['taskFinderModel']->getById($laneTaskId);
        $this->assertSame($secondSwimlaneId, (int) $updatedTask['swimlane_id']);
        $this->assertSame($sourceColumnId, (int) $updatedTask['column_id']);
        $this->assertTrue($this->container['taskStatusModel']->isClosed($laneTaskId));
    }

    public function testMoveTaskAlreadyAtTheTopReportsSuccess(): void
    {
        $projectId = $this->createProject('Already at top');
        $memberId = $this->createUser('top-move-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['move_task']);

        $columns = $this->columnIds($projectId);
        $this->assertGreaterThanOrEqual(2, count($columns));

        $closedId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Closed at top',
            'project_id' => $projectId,
            'column_id' => $columns[0],
        ]);
        $this->assertSame(1, (int) $this->container['taskFinderModel']->getById($closedId)['position']);
        $this->assertTrue($this->container['taskStatusModel']->close($closedId));
        $beforeClosed = $this->container['taskFinderModel']->getById($closedId);

        $closed = $this->decodeToolResult($this->callTool($memberId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $closedId,
            'column_id' => $columns[0],
        ]));
        $this->assertTrue((bool) $closed['success']);
        $this->assertSame($beforeClosed, $this->container['taskFinderModel']->getById($closedId));

        $openTopId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Open at top',
            'project_id' => $projectId,
            'column_id' => $columns[1],
        ]);
        $openLowerId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Open below',
            'project_id' => $projectId,
            'column_id' => $columns[1],
        ]);
        $this->assertSame(1, (int) $this->container['taskFinderModel']->getById($openTopId)['position']);
        $this->assertSame(2, (int) $this->container['taskFinderModel']->getById($openLowerId)['position']);

        $openTop = $this->decodeToolResult($this->callTool($memberId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $openTopId,
            'column_id' => $columns[1],
        ]));
        $this->assertTrue((bool) $openTop['success']);
        $this->assertSame(1, (int) $this->container['taskFinderModel']->getById($openTopId)['position']);
        $this->assertSame(2, (int) $this->container['taskFinderModel']->getById($openLowerId)['position']);

        $openLower = $this->decodeToolResult($this->callTool($memberId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $openLowerId,
            'column_id' => $columns[1],
        ]));
        $this->assertTrue((bool) $openLower['success']);
        $this->assertSame(1, (int) $this->container['taskFinderModel']->getById($openLowerId)['position']);
        $this->assertSame($columns[1], (int) $this->container['taskFinderModel']->getById($openLowerId)['column_id']);
        $this->assertSame(2, (int) $this->container['taskFinderModel']->getById($openTopId)['position']);
    }

    public function testUpdateTaskReportsTheMoveWhenTheFieldUpdateFails(): void
    {
        $projectId = $this->createProject('Move then field failure');
        $memberId = $this->createUser('partial-update-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['update_task']);

        $columns = $this->columnIds($projectId);
        $this->assertGreaterThanOrEqual(2, count($columns));
        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Original title',
            'project_id' => $projectId,
            'column_id' => $columns[0],
        ]);

        unset($this->container['taskModificationModel']);
        $this->container['taskModificationModel'] = new class {
            public function update(array $values, $fire_events = true)
            {
                return false;
            }
        };

        $response = $this->callTool($memberId, 'update_task', [
            'task_id' => $taskId,
            'column_id' => $columns[1],
            'title' => 'New title',
        ]);
        $this->assertArrayNotHasKey('error', $response);
        $this->assertTrue($response['result']['isError']);
        $this->assertSame(
            'The task was already moved, but the title or description could not be updated',
            $response['result']['content'][0]['text']
        );

        $task = $this->container['taskFinderModel']->getById($taskId);
        $this->assertSame($columns[1], (int) $task['column_id']);
        $this->assertSame(1, (int) $task['position']);
        $this->assertSame('Original title', $task['title']);
    }

    public function testCustomRoleColumnAllowListAllowsOnlyThatPair(): void
    {
        $projectId = $this->createProject('Allow list board');
        $userId = $this->createUser('allow-list-dev');
        $roleId = $this->container['projectRoleModel']->create($projectId, 'Developer');
        $this->assertNotFalse($roleId);
        $this->addMember($projectId, $userId, 'Developer');
        $this->enableEndpoints($userId, ['update_task', 'move_task']);

        $columns = $this->columnIds($projectId);
        $this->assertGreaterThanOrEqual(3, count($columns));
        $sourceColumnId = $columns[0];
        $allowedColumnId = $columns[1];
        $blockedColumnId = $columns[2];
        $this->allowColumnMove($projectId, (int) $roleId, $sourceColumnId, $allowedColumnId);

        $secondSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Second');
        $movableId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Allowed pair',
            'project_id' => $projectId,
            'column_id' => $sourceColumnId,
        ]);
        $blockedId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Blocked pair',
            'project_id' => $projectId,
            'column_id' => $sourceColumnId,
        ]);
        $laneId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Same column lane',
            'project_id' => $projectId,
            'column_id' => $sourceColumnId,
        ]);
        $beforeBlocked = $this->container['taskFinderModel']->getById($blockedId);

        $moved = $this->decodeToolResult($this->callTool($userId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $movableId,
            'column_id' => $allowedColumnId,
        ]));
        $this->assertTrue((bool) $moved['success']);
        $this->assertSame($allowedColumnId, (int) $this->container['taskFinderModel']->getById($movableId)['column_id']);

        $back = $this->decodeToolResult($this->callTool($userId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $movableId,
            'column_id' => $sourceColumnId,
        ]));
        $this->assertTrue((bool) $back['success']);
        $this->assertSame($sourceColumnId, (int) $this->container['taskFinderModel']->getById($movableId)['column_id']);

        $this->assertForbiddenTool($this->callTool($userId, 'update_task', [
            'task_id' => $blockedId,
            'column_id' => $blockedColumnId,
        ]));
        $this->assertSame($beforeBlocked, $this->container['taskFinderModel']->getById($blockedId));

        $lane = $this->decodeToolResult($this->callTool($userId, 'update_task', [
            'task_id' => $laneId,
            'swimlane_id' => $secondSwimlaneId,
        ]));
        $this->assertTrue((bool) $lane['success']);
        $afterLane = $this->container['taskFinderModel']->getById($laneId);
        $this->assertSame($secondSwimlaneId, (int) $afterLane['swimlane_id']);
        $this->assertSame($sourceColumnId, (int) $afterLane['column_id']);
    }

    public function testTaskMoveRestrictionOverridesColumnAllowList(): void
    {
        $projectId = $this->createProject('Move rule wins');
        $userId = $this->createUser('move-rule-dev');
        $roleId = $this->container['projectRoleModel']->create($projectId, 'Developer');
        $this->assertNotFalse($roleId);
        $this->addMember($projectId, $userId, 'Developer');
        $this->enableEndpoints($userId, ['update_task', 'move_task']);

        $columns = $this->columnIds($projectId);
        $this->assertGreaterThanOrEqual(2, count($columns));
        $this->allowColumnMove($projectId, (int) $roleId, $columns[0], $columns[1]);
        $this->assertNotFalse($this->container['projectRoleRestrictionModel']->create(
            $projectId,
            (int) $roleId,
            ProjectRoleRestrictionModel::RULE_TASK_MOVE
        ));

        $secondSwimlaneId = (int) $this->container['swimlaneModel']->create($projectId, 'Second');
        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Cannot move',
            'project_id' => $projectId,
            'column_id' => $columns[0],
        ]);
        $before = $this->container['taskFinderModel']->getById($taskId);

        $this->assertForbiddenTool($this->callTool($userId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $taskId,
            'column_id' => $columns[1],
        ]));
        $this->assertForbiddenTool($this->callTool($userId, 'update_task', [
            'task_id' => $taskId,
            'swimlane_id' => $secondSwimlaneId,
        ]));
        $this->assertSame($before, $this->container['taskFinderModel']->getById($taskId));
    }

    public function testCustomRoleWithoutColumnPairsCanMoveATask(): void
    {
        $projectId = $this->createProject('No pairs');
        $userId = $this->createUser('no-pairs-dev');
        $roleId = $this->container['projectRoleModel']->create($projectId, 'Developer');
        $this->assertNotFalse($roleId);
        $this->addMember($projectId, $userId, 'Developer');
        $this->enableEndpoints($userId, ['update_task']);

        $columns = $this->columnIds($projectId);
        $this->assertGreaterThanOrEqual(2, count($columns));
        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Any column',
            'project_id' => $projectId,
            'column_id' => $columns[0],
        ]);

        $updated = $this->decodeToolResult($this->callTool($userId, 'update_task', [
            'task_id' => $taskId,
            'column_id' => $columns[1],
        ]));
        $this->assertTrue((bool) $updated['success']);
        $this->assertSame($columns[1], (int) $this->container['taskFinderModel']->getById($taskId)['column_id']);
    }

    public function testOnlyAssignedColumnPairFollowsTheOwner(): void
    {
        $projectId = $this->createProject('Owner pairs');
        $userId = $this->createUser('owner-pair-dev');
        $otherId = $this->createUser('owner-pair-other');
        $roleId = $this->container['projectRoleModel']->create($projectId, 'Developer');
        $this->assertNotFalse($roleId);
        $this->addMember($projectId, $userId, 'Developer');
        $this->addMember($projectId, $otherId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($userId, ['move_task', 'update_task']);

        $columns = $this->columnIds($projectId);
        $this->assertGreaterThanOrEqual(2, count($columns));
        $this->allowColumnMove($projectId, (int) $roleId, $columns[0], $columns[1], true);

        $ownedId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Mine',
            'project_id' => $projectId,
            'column_id' => $columns[0],
            'owner_id' => $userId,
        ]);
        $otherTaskId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Theirs',
            'project_id' => $projectId,
            'column_id' => $columns[0],
            'owner_id' => $otherId,
        ]);
        $unassignedId = (int) $this->container['taskCreationModel']->create([
            'title' => 'Nobody',
            'project_id' => $projectId,
            'column_id' => $columns[0],
        ]);

        $moved = $this->decodeToolResult($this->callTool($userId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $ownedId,
            'column_id' => $columns[1],
        ]));
        $this->assertTrue((bool) $moved['success']);
        $this->assertSame($columns[1], (int) $this->container['taskFinderModel']->getById($ownedId)['column_id']);

        $beforeOther = $this->container['taskFinderModel']->getById($otherTaskId);
        $beforeUnassigned = $this->container['taskFinderModel']->getById($unassignedId);

        $this->assertForbiddenTool($this->callTool($userId, 'move_task', [
            'project_id' => $projectId,
            'task_id' => $otherTaskId,
            'column_id' => $columns[1],
        ]));
        $this->assertForbiddenTool($this->callTool($userId, 'update_task', [
            'task_id' => $unassignedId,
            'column_id' => $columns[1],
        ]));
        $this->assertSame($beforeOther, $this->container['taskFinderModel']->getById($otherTaskId));
        $this->assertSame($beforeUnassigned, $this->container['taskFinderModel']->getById($unassignedId));
    }

    public function testGetSwimlanesListsActiveUnlessInactiveAreRequested(): void
    {
        $projectId = $this->createProject('Swimlane listing');
        $viewerId = $this->createUser('swimlane-reader');
        $this->addMember($projectId, $viewerId, Role::PROJECT_VIEWER);

        $activeId = (int) $this->container['swimlaneModel']->getFirstActiveSwimlaneId($projectId);
        $disabledId = (int) $this->container['swimlaneModel']->create($projectId, 'Retired');
        $this->assertGreaterThan(0, $disabledId);
        $this->assertTrue($this->container['swimlaneModel']->disable($projectId, $disabledId));

        $activeOnly = $this->decodeToolResult($this->callTool($viewerId, 'get_swimlanes', [
            'project_id' => $projectId,
        ]));
        $this->assertSame([$activeId], array_map('intval', array_column($activeOnly, 'id')));

        $withInactive = $this->decodeToolResult($this->callTool($viewerId, 'get_swimlanes', [
            'project_id' => $projectId,
            'include_inactive' => true,
        ]));
        $ids = array_map('intval', array_column($withInactive, 'id'));
        sort($ids);
        $expected = [$activeId, $disabledId];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    public function testGetSwimlanesRejectsNonBooleanIncludeInactive(): void
    {
        $projectId = $this->createProject('Bad include inactive');
        $viewerId = $this->createUser('bad-include-viewer');
        $this->addMember($projectId, $viewerId, Role::PROJECT_VIEWER);

        foreach ([1, 0, 'true', 'yes', null] as $includeInactive) {
            $response = $this->callTool($viewerId, 'get_swimlanes', [
                'project_id' => $projectId,
                'include_inactive' => $includeInactive,
            ]);
            $this->assertArrayNotHasKey('error', $response);
            $this->assertTrue($response['result']['isError']);
            $this->assertSame(
                'Invalid arguments: include_inactive must be a boolean',
                $response['result']['content'][0]['text']
            );
        }
    }
}
