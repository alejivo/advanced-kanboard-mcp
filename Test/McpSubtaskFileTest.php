<?php

require_once __DIR__ . '/McpTestCase.php';

use Kanboard\Core\ObjectStorage\FileStorage;
use Kanboard\Core\Security\Role;
use Kanboard\Model\ProjectRoleRestrictionModel;
use Kanboard\Model\SubtaskModel;
use Kanboard\Model\TaskFileModel;

class McpSubtaskFileTest extends McpTestCase
{
    private ?string $objectStorageDir = null;

    protected function tearDown(): void
    {
        if ($this->objectStorageDir !== null && is_dir($this->objectStorageDir)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->objectStorageDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->objectStorageDir);
            $this->objectStorageDir = null;
        }

        parent::tearDown();
    }

    /**
     * Kanboard's unit Base mocks put/remove on objectStorage. File round-trips need a real store.
     */
    private function useRealObjectStorage(): void
    {
        $this->objectStorageDir = sys_get_temp_dir() . '/kanboard-mcp-files-' . uniqid('', true);
        $this->assertTrue(mkdir($this->objectStorageDir, 0777, true));
        $this->container['objectStorage'] = new FileStorage($this->objectStorageDir);
    }

    public function testMemberCreatesUpdatesAndDeletesSubtask(): void
    {
        $projectId = $this->createProject('Subtask CRUD');
        $memberId = $this->createUser('subtask-member');
        $assigneeId = $this->createUser('subtask-assignee');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->addMember($projectId, $assigneeId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, [
            'create_subtask',
            'update_subtask',
            'delete_subtask',
            'get_subtasks',
            'get_subtask',
        ]);

        $taskId = $this->createTask($projectId, 'Parent', $memberId);
        $created = $this->decodeToolResult($this->callTool($memberId, 'create_subtask', [
            'task_id' => $taskId,
            'title' => 'Write tests',
            'user_id' => $assigneeId,
            'status' => SubtaskModel::STATUS_TODO,
        ]));
        $subtaskId = (int) $created['subtask_id'];
        $this->assertGreaterThan(0, $subtaskId);

        $updated = $this->decodeToolResult($this->callTool($memberId, 'update_subtask', [
            'subtask_id' => $subtaskId,
            'status' => SubtaskModel::STATUS_DONE,
            'title' => 'Write tests done',
        ]));
        $this->assertTrue($updated['success']);

        $detail = $this->decodeToolResult($this->callTool($memberId, 'get_subtask', [
            'subtask_id' => $subtaskId,
        ]));
        $this->assertSame('Write tests done', $detail['title']);
        $this->assertSame(SubtaskModel::STATUS_DONE, $detail['status']);
        $this->assertSame($assigneeId, $detail['user_id']);
        $this->assertArrayNotHasKey('timer_start_date', $detail);
        $this->assertArrayNotHasKey('is_timer_started', $detail);

        $listed = $this->decodeToolResult($this->callTool($memberId, 'get_subtasks', [
            'task_id' => $taskId,
        ]));
        $this->assertCount(1, $listed);
        $this->assertSame($subtaskId, $listed[0]['id']);

        $deleted = $this->decodeToolResult($this->callTool($memberId, 'delete_subtask', [
            'subtask_id' => $subtaskId,
        ]));
        $this->assertTrue($deleted['success']);
        $this->assertEmpty($this->container['subtaskModel']->getById($subtaskId));
    }

    public function testCreateSubtaskRejectsNonAssignableUser(): void
    {
        $projectId = $this->createProject('Subtask assignee');
        $memberId = $this->createUser('subtask-owner');
        $outsiderId = $this->createUser('subtask-outsider');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['create_subtask']);

        $taskId = $this->createTask($projectId, 'Parent', $memberId);
        $response = $this->callTool($memberId, 'create_subtask', [
            'task_id' => $taskId,
            'title' => 'Blocked assignee',
            'user_id' => $outsiderId,
        ]);
        $this->assertTrue($response['result']['isError']);
        $this->assertSame(
            'User is not an assignable member of this project',
            $response['result']['content'][0]['text']
        );
    }

    public function testViewerCanReadSubtasksAndCannotWrite(): void
    {
        $projectId = $this->createProject('Viewer subtasks');
        $memberId = $this->createUser('subtask-writer');
        $viewerId = $this->createUser('subtask-viewer');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->addMember($projectId, $viewerId, Role::PROJECT_VIEWER);
        $this->enableEndpoints($memberId, ['create_subtask']);
        $this->enableEndpoints($viewerId, ['get_subtasks', 'create_subtask']);

        $taskId = $this->createTask($projectId, 'Visible', $memberId);
        $created = $this->decodeToolResult($this->callTool($memberId, 'create_subtask', [
            'task_id' => $taskId,
            'title' => 'Readable',
        ]));

        $listed = $this->decodeToolResult($this->callTool($viewerId, 'get_subtasks', [
            'task_id' => $taskId,
        ]));
        $this->assertCount(1, $listed);
        $this->assertSame((int) $created['subtask_id'], $listed[0]['id']);

        $this->assertUnknownTool($this->callTool($viewerId, 'create_subtask', [
            'task_id' => $taskId,
            'title' => 'Should fail',
        ]), 'create_subtask');
    }

    public function testHiddenProjectSubtaskIsForbidden(): void
    {
        $visibleId = $this->createProject('Visible board');
        $hiddenId = $this->createProject('Hidden board');
        $memberId = $this->createUser('subtask-scope');
        $this->addMember($visibleId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['get_subtask', 'get_subtasks']);

        $hiddenTaskId = $this->createTask($hiddenId, 'Secret', 0);
        $subtaskId = (int) $this->container['subtaskModel']->create([
            'task_id' => $hiddenTaskId,
            'title' => 'Secret subtask',
        ]);
        $this->assertGreaterThan(0, $subtaskId);

        $this->assertForbiddenTool($this->callTool($memberId, 'get_subtask', [
            'subtask_id' => $subtaskId,
        ]));
        $this->assertForbiddenTool($this->callTool($memberId, 'get_subtasks', [
            'task_id' => $hiddenTaskId,
        ]));
    }

    public function testMemberUploadsDownloadsAndDeletesTaskFile(): void
    {
        $this->useRealObjectStorage();

        $projectId = $this->createProject('Task files');
        $memberId = $this->createUser('file-member');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, [
            'create_task_file',
            'get_task_files',
            'get_task_file',
            'download_task_file',
            'delete_task_file',
        ]);

        $taskId = $this->createTask($projectId, 'With file', $memberId);
        $payload = base64_encode('hello mcp');
        $created = $this->decodeToolResult($this->callTool($memberId, 'create_task_file', [
            'task_id' => $taskId,
            'filename' => 'notes.txt',
            'blob' => $payload,
        ]));
        $fileId = (int) $created['file_id'];
        $this->assertGreaterThan(0, $fileId);

        $row = $this->container['db']->table(TaskFileModel::TABLE)->eq('id', $fileId)->findOne();
        $this->assertNotEmpty($row);
        $this->assertSame($memberId, (int) $row['user_id']);
        $this->assertSame('hello mcp', $this->container['objectStorage']->get($row['path']));

        $meta = $this->decodeToolResult($this->callTool($memberId, 'get_task_file', [
            'file_id' => $fileId,
        ]));
        $this->assertSame('notes.txt', $meta['name']);
        $this->assertSame($memberId, $meta['user_id']);
        $this->assertArrayNotHasKey('path', $meta);
        $this->assertArrayNotHasKey('etag', $meta);

        $listed = $this->decodeToolResult($this->callTool($memberId, 'get_task_files', [
            'task_id' => $taskId,
        ]));
        $this->assertCount(1, $listed);
        $this->assertArrayNotHasKey('path', $listed[0]);

        $downloaded = $this->decodeToolResult($this->callTool($memberId, 'download_task_file', [
            'file_id' => $fileId,
        ]));
        $this->assertSame('notes.txt', $downloaded['filename']);
        $this->assertSame($payload, $downloaded['blob']);

        $deleted = $this->decodeToolResult($this->callTool($memberId, 'delete_task_file', [
            'file_id' => $fileId,
        ]));
        $this->assertTrue($deleted['success']);
        $this->assertEmpty($this->container['taskFileModel']->getById($fileId));
    }

    public function testCreateTaskFileRejectsPathSeparators(): void
    {
        $projectId = $this->createProject('Bad filename');
        $memberId = $this->createUser('file-path');
        $this->addMember($projectId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['create_task_file']);

        $taskId = $this->createTask($projectId, 'Parent', $memberId);
        $response = $this->callTool($memberId, 'create_task_file', [
            'task_id' => $taskId,
            'filename' => '../evil.txt',
            'blob' => base64_encode('x'),
        ]);
        $this->assertTrue($response['result']['isError']);
        $this->assertSame(
            'Invalid arguments: filename must not contain path separators or null bytes',
            $response['result']['content'][0]['text']
        );
    }

    public function testHiddenProjectFileIsForbidden(): void
    {
        $visibleId = $this->createProject('Visible files');
        $hiddenId = $this->createProject('Hidden files');
        $memberId = $this->createUser('file-scope');
        $this->addMember($visibleId, $memberId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($memberId, ['get_task_file', 'download_task_file']);

        $hiddenTaskId = $this->createTask($hiddenId, 'Secret file task', 0);
        $fileId = (int) $this->container['taskFileModel']->uploadContent(
            $hiddenTaskId,
            'secret.txt',
            base64_encode('secret')
        );
        $this->assertGreaterThan(0, $fileId);

        $this->assertForbiddenTool($this->callTool($memberId, 'get_task_file', [
            'file_id' => $fileId,
        ]));
        $this->assertForbiddenTool($this->callTool($memberId, 'download_task_file', [
            'file_id' => $fileId,
        ]));
    }

    public function testCustomRoleBlockedByTaskUpdateAssigned(): void
    {
        $projectId = $this->createProject('Assigned-only custom');
        $customId = $this->createUser('custom-assigned');
        $ownerId = $this->createUser('task-owner');
        $roleId = $this->container['projectRoleModel']->create($projectId, 'Developer');
        $this->assertNotFalse($roleId);
        $this->assertNotFalse($this->container['projectRoleRestrictionModel']->create(
            $projectId,
            (int) $roleId,
            ProjectRoleRestrictionModel::RULE_TASK_UPDATE_ASSIGNED
        ));
        $this->addMember($projectId, $customId, 'Developer');
        $this->addMember($projectId, $ownerId, Role::PROJECT_MEMBER);
        $this->enableEndpoints($customId, [
            'create_subtask',
            'create_task_file',
            'delete_subtask',
            'delete_task_file',
        ]);

        $foreignTaskId = $this->createTask($projectId, 'Owned by other', $ownerId);
        $ownTaskId = $this->createTask($projectId, 'Owned by custom', $customId);

        $this->assertForbiddenTool($this->callTool($customId, 'create_subtask', [
            'task_id' => $foreignTaskId,
            'title' => 'Blocked',
        ]));
        $this->assertForbiddenTool($this->callTool($customId, 'create_task_file', [
            'task_id' => $foreignTaskId,
            'filename' => 'blocked.txt',
            'blob' => base64_encode('no'),
        ]));

        $created = $this->decodeToolResult($this->callTool($customId, 'create_subtask', [
            'task_id' => $ownTaskId,
            'title' => 'Allowed',
        ]));
        $this->assertGreaterThan(0, (int) $created['subtask_id']);

        $file = $this->decodeToolResult($this->callTool($customId, 'create_task_file', [
            'task_id' => $ownTaskId,
            'filename' => 'allowed.txt',
            'blob' => base64_encode('yes'),
        ]));
        $this->assertGreaterThan(0, (int) $file['file_id']);
    }

    private function createTask(int $projectId, string $title, int $ownerId): int
    {
        $taskId = (int) $this->container['taskCreationModel']->create([
            'title' => $title,
            'project_id' => $projectId,
            'owner_id' => $ownerId,
            'creator_id' => $ownerId,
        ]);
        $this->assertGreaterThan(0, $taskId);

        return $taskId;
    }
}
