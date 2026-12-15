<?php
declare(strict_types=1);

namespace Kanboard\Plugin\AdvancedModelContextProtocol\Core;

use Kanboard\Core\Base;
use Kanboard\Core\ObjectStorage\ObjectStorageException;
use Kanboard\Core\Security\Role;
use Kanboard\Model\ColumnModel;
use Kanboard\Model\SubtaskModel;
use Kanboard\Model\SwimlaneModel;
use Kanboard\Model\TaskFileModel;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\AdvancedModelContextProtocol\Model\McpEndpointGatewayModel;
use InvalidArgumentException;
use Throwable;
use Traversable;

/**
 * MCP Server for Kanboard
 *
 * Implements Model Context Protocol JSON-RPC 2.0 specification.
 * Every tool and resource is scoped to the authenticated user supplied via
 * $userId; no global data is ever returned.
 */
class McpServer extends Base
{
    private const LATEST_PROTOCOL_VERSION = '2025-11-25';

    /**
     * @var array<int,string>
     */
    private const SUPPORTED_PROTOCOL_VERSIONS = [
        '2025-11-25',
        '2025-06-18',
        '2025-03-26',
        '2024-11-05',
    ];

    private int $userId;
    private McpAccess $access;

    /** @var array<string,bool>|null Gateway bits for the token user, loaded once per request */
    private ?array $enabledEndpoints = null;

    public function __construct($container, int $userId)
    {
        $this->container = $container;
        $this->userId    = $userId;
        $this->access    = new McpAccess($container, $userId);
    }

    // -----------------------------------------------------------------------
    // Dispatch
    // -----------------------------------------------------------------------

    public function handleRequest(array $request): ?array
    {
        if (!isset($request['jsonrpc']) || $request['jsonrpc'] !== '2.0') {
            return $this->errorResponse(-32600, 'Invalid Request', $request['id'] ?? null);
        }

        if (isset($request['params']) && !is_array($request['params'])) {
            return $this->errorResponse(-32602, 'Invalid params', $request['id'] ?? null);
        }

        $method = isset($request['method']) && is_string($request['method']) ? $request['method'] : '';
        $params = $request['params'] ?? [];
        $id     = $request['id'] ?? null;

        try {
            switch ($method) {
                case 'initialize':
                    return $this->initialize($params, $id);

                case 'notifications/initialized':
                case 'initialized':
                    return $this->initialized();

                case 'tools/list':
                    return $this->listTools($params, $id);

                case 'tools/call':
                    return $this->callTool($params, $id);

                case 'resources/list':
                    return $this->listResources($params, $id);

                case 'resources/templates/list':
                    return $this->listResourceTemplates($params, $id);

                case 'resources/read':
                    return $this->readResource($params, $id);

                case 'ListOfferings':
                case 'listOfferings':
                    return $this->listOfferings($id);

                case 'ping':
                    return $this->ping($id);

                default:
                    return $this->errorResponse(-32601, 'Method not found: ' . $method, $id);
            }
        } catch (Throwable $exception) {
            $this->logThrowable('Unhandled MCP request failure', $exception);
            return $this->errorResponse(-32603, 'Internal error', $id);
        }
    }

    // -----------------------------------------------------------------------
    // Protocol
    // -----------------------------------------------------------------------

    private function initialize(array $params, int|string|null $id): array
    {
        $requestedVersion = isset($params['protocolVersion']) && is_string($params['protocolVersion'])
            ? $params['protocolVersion']
            : null;

        $negotiatedVersion = in_array($requestedVersion, self::SUPPORTED_PROTOCOL_VERSIONS, true)
            ? $requestedVersion
            : self::LATEST_PROTOCOL_VERSION;

        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => [
                'protocolVersion' => $negotiatedVersion,
                'capabilities'    => [
                    'tools'     => ['listChanged' => false],
                    'resources' => ['listChanged' => false],
                ],
                'serverInfo' => [
                    'name'        => 'kanboard-mcp',
                    'title'       => 'Kanboard MCP Server',
                    'version'     => '1.2.2',
                    'description' => 'Kanboard project-management tools and resources via MCP.',
                ],
                'instructions' => 'Use the available Kanboard tools to manage projects, tasks, subtasks, task files, columns, categories, and swimlanes. You can only see and modify boards you have access to.',
            ],
        ];
    }

    private function initialized(): ?array
    {
        return null;
    }

    // -----------------------------------------------------------------------
    // Tool list
    // -----------------------------------------------------------------------

    private function listTools(array $params, int|string|null $id): array
    {
        $cursor = $params['cursor'] ?? null;
        if ($cursor !== null && !is_string($cursor)) {
            return $this->errorResponse(-32602, 'Invalid params: cursor must be a string', $id);
        }

        $tools = [
            [
                'name'        => 'get_projects',
                'description' => 'Get all projects visible to you',
                'inputSchema' => ['type' => 'object', 'additionalProperties' => false],
            ],
            [
                'name'        => 'create_project',
                'description' => 'Create a new project (requires app-admin or app-manager role)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'name'        => ['type' => 'string', 'description' => 'Project name'],
                        'description' => ['type' => 'string', 'description' => 'Project description'],
                    ],
                    'required' => ['name'],
                ],
            ],
            [
                'name'        => 'get_tasks',
                'description' => 'Get tasks from a project',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'project_id' => ['type' => 'integer', 'description' => 'Project ID'],
                        'status_id'  => [
                            'type'        => 'integer',
                            'description' => 'Status ID (1 for active, 0 for archived)',
                            'enum'        => [TaskModel::STATUS_CLOSED, TaskModel::STATUS_OPEN],
                            'default'     => TaskModel::STATUS_OPEN,
                        ],
                    ],
                    'required' => ['project_id'],
                ],
            ],
            [
                'name'        => 'create_task',
                'description' => 'Create a new task',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'project_id'  => ['type' => 'integer', 'description' => 'Project ID'],
                        'title'       => ['type' => 'string',  'description' => 'Task title'],
                        'description' => ['type' => 'string',  'description' => 'Task description'],
                        'column_id'   => ['type' => 'integer', 'description' => 'Column ID'],
                        'swimlane_id' => ['type' => 'integer', 'description' => 'Swimlane ID'],
                    ],
                    'required' => ['project_id', 'title'],
                ],
            ],
            [
                'name'        => 'update_task',
                'description' => 'Update an existing task',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'task_id'     => ['type' => 'integer', 'description' => 'Task ID'],
                        'title'       => ['type' => 'string',  'description' => 'Task title'],
                        'description' => ['type' => 'string',  'description' => 'Task description'],
                        'column_id'   => ['type' => 'integer', 'description' => 'Column ID'],
                        'swimlane_id' => ['type' => 'integer', 'description' => 'Swimlane ID'],
                    ],
                    'required' => ['task_id'],
                ],
            ],
            [
                'name'        => 'get_columns',
                'description' => 'Get columns for a project',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['project_id' => ['type' => 'integer', 'description' => 'Project ID']],
                    'required'   => ['project_id'],
                ],
            ],
            [
                'name'        => 'move_task',
                'description' => 'Move a task to another column and, optionally, another swimlane in the same project',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'project_id'  => ['type' => 'integer', 'description' => 'Project ID'],
                        'task_id'     => ['type' => 'integer', 'description' => 'Task ID'],
                        'column_id'   => ['type' => 'integer', 'description' => 'Target column ID'],
                        'swimlane_id' => ['type' => 'integer', 'description' => 'Swimlane ID'],
                    ],
                    'required' => ['project_id', 'task_id', 'column_id'],
                ],
            ],
            [
                'name'        => 'get_task_details',
                'description' => 'Get detailed information about a specific task',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['task_id' => ['type' => 'integer', 'description' => 'Task ID']],
                    'required'   => ['task_id'],
                ],
            ],
            [
                'name'        => 'delete_task',
                'description' => 'Delete a task (managers can delete any task; members can only delete their own)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['task_id' => ['type' => 'integer', 'description' => 'Task ID']],
                    'required'   => ['task_id'],
                ],
            ],
            [
                'name'        => 'assign_task',
                'description' => 'Assign a task to a user',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'task_id' => ['type' => 'integer', 'description' => 'Task ID'],
                        'user_id' => ['type' => 'integer', 'description' => 'User ID'],
                    ],
                    'required' => ['task_id', 'user_id'],
                ],
            ],
            [
                'name'        => 'set_task_due_date',
                'description' => 'Set due date for a task',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'task_id'  => ['type' => 'integer', 'description' => 'Task ID'],
                        'due_date' => ['type' => 'string',  'description' => 'Due date in YYYY-MM-DD format'],
                    ],
                    'required' => ['task_id', 'due_date'],
                ],
            ],
            [
                'name'        => 'add_task_comment',
                'description' => 'Add a comment to a task',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'task_id' => ['type' => 'integer', 'description' => 'Task ID'],
                        'comment' => ['type' => 'string',  'description' => 'Comment text'],
                    ],
                    'required' => ['task_id', 'comment'],
                ],
            ],
            [
                'name'        => 'get_users',
                'description' => 'Get users (returns id, username, name only). Admins see all active users; others see members of their visible projects.',
                'inputSchema' => ['type' => 'object', 'additionalProperties' => false],
            ],
            [
                'name'        => 'get_task_comments',
                'description' => 'Get all comments for a task',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['task_id' => ['type' => 'integer', 'description' => 'Task ID']],
                    'required'   => ['task_id'],
                ],
            ],
            [
                'name'        => 'get_subtasks',
                'description' => 'List subtasks for a task',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['task_id' => ['type' => 'integer', 'description' => 'Task ID']],
                    'required'   => ['task_id'],
                ],
            ],
            [
                'name'        => 'get_subtask',
                'description' => 'Get one subtask',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['subtask_id' => ['type' => 'integer', 'description' => 'Subtask ID']],
                    'required'   => ['subtask_id'],
                ],
            ],
            [
                'name'        => 'create_subtask',
                'description' => 'Create a subtask on a task',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'task_id'        => ['type' => 'integer', 'description' => 'Task ID'],
                        'title'          => ['type' => 'string',  'description' => 'Subtask title'],
                        'user_id'        => ['type' => 'integer', 'description' => 'Assignee user ID (0 or omit for unassigned)'],
                        'time_estimated' => ['type' => 'number',  'description' => 'Estimated time'],
                        'time_spent'     => ['type' => 'number',  'description' => 'Time spent'],
                        'status'         => [
                            'type'        => 'integer',
                            'description' => 'Status (0 todo, 1 in progress, 2 done)',
                            'enum'        => [
                                SubtaskModel::STATUS_TODO,
                                SubtaskModel::STATUS_INPROGRESS,
                                SubtaskModel::STATUS_DONE,
                            ],
                        ],
                    ],
                    'required' => ['task_id', 'title'],
                ],
            ],
            [
                'name'        => 'update_subtask',
                'description' => 'Update a subtask',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'subtask_id'     => ['type' => 'integer', 'description' => 'Subtask ID'],
                        'task_id'        => ['type' => 'integer', 'description' => 'Move the subtask to this task ID'],
                        'title'          => ['type' => 'string',  'description' => 'Subtask title'],
                        'user_id'        => ['type' => 'integer', 'description' => 'Assignee user ID (0 to unassign)'],
                        'time_estimated' => ['type' => 'number',  'description' => 'Estimated time'],
                        'time_spent'     => ['type' => 'number',  'description' => 'Time spent'],
                        'status'         => [
                            'type'        => 'integer',
                            'description' => 'Status (0 todo, 1 in progress, 2 done)',
                            'enum'        => [
                                SubtaskModel::STATUS_TODO,
                                SubtaskModel::STATUS_INPROGRESS,
                                SubtaskModel::STATUS_DONE,
                            ],
                        ],
                        'position'       => ['type' => 'integer', 'description' => 'Position among the task subtasks'],
                    ],
                    'required' => ['subtask_id'],
                ],
            ],
            [
                'name'        => 'delete_subtask',
                'description' => 'Delete a subtask',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['subtask_id' => ['type' => 'integer', 'description' => 'Subtask ID']],
                    'required'   => ['subtask_id'],
                ],
            ],
            [
                'name'        => 'get_task_files',
                'description' => 'List files attached to a task',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['task_id' => ['type' => 'integer', 'description' => 'Task ID']],
                    'required'   => ['task_id'],
                ],
            ],
            [
                'name'        => 'get_task_file',
                'description' => 'Get metadata for one task file',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['file_id' => ['type' => 'integer', 'description' => 'File ID']],
                    'required'   => ['file_id'],
                ],
            ],
            [
                'name'        => 'download_task_file',
                'description' => 'Download a task file as base64',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['file_id' => ['type' => 'integer', 'description' => 'File ID']],
                    'required'   => ['file_id'],
                ],
            ],
            [
                'name'        => 'create_task_file',
                'description' => 'Attach a base64-encoded file to a task',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'task_id'  => ['type' => 'integer', 'description' => 'Task ID'],
                        'filename' => ['type' => 'string',  'description' => 'Original filename'],
                        'blob'     => ['type' => 'string',  'description' => 'Base64-encoded file contents'],
                    ],
                    'required' => ['task_id', 'filename', 'blob'],
                ],
            ],
            [
                'name'        => 'delete_task_file',
                'description' => 'Delete a task file',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['file_id' => ['type' => 'integer', 'description' => 'File ID']],
                    'required'   => ['file_id'],
                ],
            ],
            // Column management (project manager only)
            [
                'name'        => 'create_column',
                'description' => 'Add a new column to a project (project manager only)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'project_id'  => ['type' => 'integer', 'description' => 'Project ID'],
                        'title'       => ['type' => 'string',  'description' => 'Column title'],
                        'task_limit'  => ['type' => 'integer', 'description' => 'Task limit (0 for unlimited)'],
                        'description' => ['type' => 'string',  'description' => 'Column description'],
                    ],
                    'required' => ['project_id', 'title'],
                ],
            ],
            [
                'name'        => 'update_column',
                'description' => 'Modify column settings (project manager only)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'column_id'       => ['type' => 'integer', 'description' => 'Column ID'],
                        'title'           => ['type' => 'string',  'description' => 'Column title'],
                        'task_limit'      => ['type' => 'integer', 'description' => 'Task limit (0 for unlimited)'],
                        'description'     => ['type' => 'string',  'description' => 'Column description'],
                        'hide_in_dashboard' => ['type' => 'integer', 'description' => '1 to hide from dashboard, 0 to show'],
                    ],
                    'required' => ['column_id'],
                ],
            ],
            [
                'name'        => 'delete_column',
                'description' => 'Remove a column (project manager only)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['column_id' => ['type' => 'integer', 'description' => 'Column ID']],
                    'required'   => ['column_id'],
                ],
            ],
            [
                'name'        => 'reorder_columns',
                'description' => 'Change column positions (project manager only)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'project_id' => ['type' => 'integer', 'description' => 'Project ID'],
                        'column_ids' => ['type' => 'array',   'description' => 'Array of column IDs in desired order'],
                    ],
                    'required' => ['project_id', 'column_ids'],
                ],
            ],
            // Category management (project manager only)
            [
                'name'        => 'create_category',
                'description' => 'Add a task category (project manager only)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'project_id'  => ['type' => 'integer', 'description' => 'Project ID'],
                        'name'        => ['type' => 'string',  'description' => 'Category name'],
                        'description' => ['type' => 'string',  'description' => 'Category description'],
                    ],
                    'required' => ['project_id', 'name'],
                ],
            ],
            [
                'name'        => 'update_category',
                'description' => 'Modify a category (project manager only)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'category_id' => ['type' => 'integer', 'description' => 'Category ID'],
                        'name'        => ['type' => 'string',  'description' => 'Category name'],
                        'description' => ['type' => 'string',  'description' => 'Category description'],
                    ],
                    'required' => ['category_id'],
                ],
            ],
            [
                'name'        => 'delete_category',
                'description' => 'Remove a category (project manager only)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['category_id' => ['type' => 'integer', 'description' => 'Category ID']],
                    'required'   => ['category_id'],
                ],
            ],
            [
                'name'        => 'get_categories',
                'description' => 'List project categories',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => ['project_id' => ['type' => 'integer', 'description' => 'Project ID']],
                    'required'   => ['project_id'],
                ],
            ],
            // Swimlane management (project manager only)
            [
                'name'        => 'create_swimlane',
                'description' => 'Add a swimlane (project manager only)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'project_id'  => ['type' => 'integer', 'description' => 'Project ID'],
                        'name'        => ['type' => 'string',  'description' => 'Swimlane name'],
                        'description' => ['type' => 'string',  'description' => 'Swimlane description'],
                    ],
                    'required' => ['project_id', 'name'],
                ],
            ],
            [
                'name'        => 'update_swimlane',
                'description' => 'Modify a swimlane (project manager only)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'swimlane_id' => ['type' => 'integer', 'description' => 'Swimlane ID'],
                        'name'        => ['type' => 'string',  'description' => 'Swimlane name'],
                        'description' => ['type' => 'string',  'description' => 'Swimlane description'],
                    ],
                    'required' => ['swimlane_id'],
                ],
            ],
            [
                'name'        => 'delete_swimlane',
                'description' => 'Remove a swimlane (project manager only)',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'project_id'  => ['type' => 'integer', 'description' => 'Project ID'],
                        'swimlane_id' => ['type' => 'integer', 'description' => 'Swimlane ID'],
                    ],
                    'required' => ['project_id', 'swimlane_id'],
                ],
            ],
            [
                'name'        => 'get_swimlanes',
                'description' => 'List the active swimlanes of a project',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'project_id'       => ['type' => 'integer', 'description' => 'Project ID'],
                        'include_inactive' => [
                            'type'        => 'boolean',
                            'description' => 'Also list disabled swimlanes',
                            'default'     => false,
                        ],
                    ],
                    'required' => ['project_id'],
                ],
            ],
        ];

        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => ['tools' => $this->exposedDefinitions($tools, McpCatalog::KIND_TOOL, 'name')],
        ];
    }

    // -----------------------------------------------------------------------
    // Tool dispatch
    // -----------------------------------------------------------------------

    private function callTool(array $params, int|string|null $id): array
    {
        if (!isset($params['name']) || !is_string($params['name']) || trim($params['name']) === '') {
            return $this->errorResponse(-32602, 'Invalid params: name is required and must be a non-empty string', $id);
        }

        // A non-object arguments value is rejected before any catalog lookup so
        // the error does not reveal whether the name exists.
        if (array_key_exists('arguments', $params) && !is_array($params['arguments'])) {
            return $this->errorResponse(-32602, 'Invalid params: arguments must be an object', $id);
        }

        $toolName  = $params['name'];
        $arguments = $params['arguments'] ?? [];

        // Capability is evaluated before the gateway bit. The grant lookup is
        // outside the dispatch try so a query failure is not treated as enabled
        // and does not enter dispatchTool.
        $rejection = $this->rejectHiddenOrDisabledTool($toolName, $id);
        if ($rejection !== null) {
            return $rejection;
        }

        try {
            return $this->dispatchTool($toolName, $arguments, $id);
        } catch (InvalidArgumentException $exception) {
            return $this->createToolExecutionErrorResponse($exception->getMessage(), $id);
        } catch (Throwable $exception) {
            $this->logThrowable(sprintf('Tool execution failed for %s', $toolName), $exception);
            return $this->createToolExecutionErrorResponse('Tool execution failed', $id);
        }
    }

    /**
     * @param array<string,mixed> $args
     */
    private function dispatchTool(string $toolName, array $args, int|string|null $id): array
    {
        switch ($toolName) {

            // ----------------------------------------------------------------
            case 'get_projects':
                return $this->createSuccessResponse($this->visibleProjects(), $id);

            // ----------------------------------------------------------------
            case 'create_project':
                if (!$this->access->canCreateProject()) {
                    return $this->forbiddenResponse($id);
                }

                if (!isset($args['name']) || !is_string($args['name']) || trim($args['name']) === '') {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: name must be a non-empty string', $id);
                }

                $projectId = $this->container['projectModel']->create([
                    'name'        => trim($args['name']),
                    'description' => $args['description'] ?? '',
                ], $this->userId, true);
                if ($projectId === false) {
                    return $this->createToolExecutionErrorResponse('Could not create project', $id);
                }
                return $this->createSuccessResponse(['project_id' => $projectId], $id);

            // ----------------------------------------------------------------
            case 'get_tasks':
                $projectId = $this->requirePositiveInt($args, 'project_id', $id);
                if ($projectId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: project_id must be a positive integer', $id);
                }

                if (!$this->access->canSeeProject($projectId)) {
                    return $this->forbiddenResponse($id);
                }

                $statusId = array_key_exists('status_id', $args)
                    ? (int) $args['status_id']
                    : TaskModel::STATUS_OPEN;

                if (!in_array($statusId, [TaskModel::STATUS_OPEN, TaskModel::STATUS_CLOSED], true)) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: status_id must be 0 or 1', $id);
                }

                $tasks = $this->container['taskFinderModel']->getAll($projectId, $statusId);
                return $this->createSuccessResponse(array_values($tasks), $id);

            // ----------------------------------------------------------------
            case 'create_task':
                $projectId = $this->requirePositiveInt($args, 'project_id', $id);
                if ($projectId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: project_id must be a positive integer', $id);
                }

                if (!isset($args['title']) || !is_string($args['title']) || trim($args['title']) === '') {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: title must be a non-empty string', $id);
                }

                $columnId = isset($args['column_id']) ? (int) $args['column_id'] : 0;
                if (!$this->access->canCreateTaskInColumn($projectId, $columnId)) {
                    return $this->forbiddenResponse($id);
                }

                $taskData = [
                    'project_id'  => $projectId,
                    'title'       => trim($args['title']),
                    'description' => $args['description'] ?? '',
                    'creator_id'  => $this->userId,
                ];

                if ($columnId > 0) {
                    $column = $this->access->authorizeColumn($columnId);
                    if ($column === null || (int) $column['project_id'] !== $projectId) {
                        return $this->forbiddenResponse($id);
                    }
                    $taskData['column_id'] = $columnId;
                }

                [$swimlaneId, $swimlaneError] = $this->resolveOptionalSwimlaneId($args, $projectId, $id);
                if ($swimlaneError !== null) {
                    return $swimlaneError;
                }
                if ($swimlaneId !== null) {
                    $taskData['swimlane_id'] = $swimlaneId;
                }

                $taskId = (int) $this->container['taskCreationModel']->create($taskData);
                if ($taskId <= 0) {
                    return $this->createToolExecutionErrorResponse('Could not create task', $id);
                }
                return $this->createSuccessResponse(['task_id' => $taskId], $id);

            // ----------------------------------------------------------------
            case 'update_task':
                $taskId = $this->requirePositiveInt($args, 'task_id', $id);
                if ($taskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                }

                $task = $this->access->authorizeTask($taskId);
                if ($task === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canUpdateTask($task)) {
                    return $this->forbiddenResponse($id);
                }

                $taskData = ['id' => $taskId];
                if (isset($args['title']))       $taskData['title']       = $args['title'];
                if (isset($args['description'])) $taskData['description'] = $args['description'];

                $targetColumnId = (int) $task['column_id'];
                if (isset($args['column_id'])) {
                    $colId  = (int) $args['column_id'];
                    $column = $this->access->authorizeColumn($colId);
                    if ($column === null || (int) $column['project_id'] !== (int) $task['project_id']) {
                        return $this->forbiddenResponse($id);
                    }
                    if (!$this->access->canMoveTask($task, $colId)) {
                        return $this->forbiddenResponse($id);
                    }
                    $targetColumnId = $colId;
                }

                [$swimlaneId, $swimlaneError] = $this->resolveOptionalSwimlaneId($args, (int) $task['project_id'], $id);
                if ($swimlaneError !== null) {
                    return $swimlaneError;
                }

                $swimlaneChanges = $swimlaneId !== null && $swimlaneId !== (int) $task['swimlane_id'];
                if ($swimlaneChanges && !$this->access->canMoveTask($task, $targetColumnId)) {
                    return $this->forbiddenResponse($id);
                }

                // A target equal to the current placement is not a move:
                // movePosition would pull the task to the top of its column.
                $moved = false;
                if ($swimlaneChanges || $targetColumnId !== (int) $task['column_id']) {
                    if (!$this->moveTaskToTop($task, $targetColumnId, $swimlaneId)) {
                        return $this->createSuccessResponse(['success' => false], $id);
                    }
                    $moved = true;
                }

                // $taskData always carries the id.
                $hasFieldsToWrite = count($taskData) > 1;
                if ($moved && !$hasFieldsToWrite) {
                    return $this->createSuccessResponse(['success' => true], $id);
                }

                // movePosition commits on its own, so a later field update cannot
                // undo the move. A false result here is not a failed move.
                $ok = $this->container['taskModificationModel']->update($taskData);
                if ($moved && !$ok) {
                    return $this->createToolExecutionErrorResponse(
                        'The task was already moved, but the title or description could not be updated',
                        $id
                    );
                }

                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'get_columns':
                $projectId = $this->requirePositiveInt($args, 'project_id', $id);
                if ($projectId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: project_id must be a positive integer', $id);
                }

                if (!$this->access->canSeeProject($projectId)) {
                    return $this->forbiddenResponse($id);
                }

                $columns = $this->container['columnModel']->getAll($projectId);
                return $this->createSuccessResponse(array_values($columns), $id);

            // ----------------------------------------------------------------
            case 'move_task':
                $projectId = $this->requirePositiveInt($args, 'project_id', $id);
                $taskId    = $this->requirePositiveInt($args, 'task_id',    $id);
                $columnId  = $this->requirePositiveInt($args, 'column_id',  $id);

                if ($projectId === null || $taskId === null || $columnId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: project_id, task_id, and column_id must be positive integers', $id);
                }

                $task = $this->access->authorizeTask($taskId);
                if ($task === null || (int) $task['project_id'] !== $projectId) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canMoveTask($task, $columnId)) {
                    return $this->forbiddenResponse($id);
                }

                $column = $this->access->authorizeColumn($columnId);
                if ($column === null || (int) $column['project_id'] !== $projectId) {
                    return $this->forbiddenResponse($id);
                }

                [$swimlaneId, $swimlaneError] = $this->resolveOptionalSwimlaneId($args, $projectId, $id);
                if ($swimlaneError !== null) {
                    return $swimlaneError;
                }

                $ok = $this->moveTaskToTop($task, $columnId, $swimlaneId);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'get_task_details':
                $taskId = $this->requirePositiveInt($args, 'task_id', $id);
                if ($taskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                }

                $task = $this->access->authorizeTask($taskId);
                if ($task === null) {
                    return $this->forbiddenResponse($id);
                }

                return $this->createSuccessResponse($task, $id);

            // ----------------------------------------------------------------
            case 'delete_task':
                $taskId = $this->requirePositiveInt($args, 'task_id', $id);
                if ($taskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                }

                $task = $this->access->authorizeTask($taskId);
                if ($task === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canDeleteTask($task)) {
                    return $this->forbiddenResponse($id);
                }

                $ok = $this->container['taskModel']->remove($taskId);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'assign_task':
                $taskId    = $this->requirePositiveInt($args, 'task_id', $id);
                $assigneeId = $this->requirePositiveInt($args, 'user_id', $id);

                if ($taskId === null || $assigneeId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id and user_id must be positive integers', $id);
                }

                $task = $this->access->authorizeTask($taskId);
                if ($task === null) {
                    return $this->forbiddenResponse($id);
                }

                $projectId = (int) $task['project_id'];

                if (!$this->access->canAssignTask($projectId)) {
                    return $this->forbiddenResponse($id);
                }

                // Only assignable users (active members/managers, including groups)
                $assignable = $this->container['projectUserRoleModel']->getAssignableUsers($projectId);
                if (!array_key_exists($assigneeId, $assignable)) {
                    return $this->createToolExecutionErrorResponse('User is not an assignable member of this project', $id);
                }

                $ok = $this->container['taskModificationModel']->update(['id' => $taskId, 'owner_id' => $assigneeId]);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'set_task_due_date':
                $taskId = $this->requirePositiveInt($args, 'task_id', $id);
                if ($taskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                }

                if (!isset($args['due_date']) || !is_string($args['due_date']) || trim($args['due_date']) === '') {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: due_date must be a non-empty string', $id);
                }

                $task = $this->access->authorizeTask($taskId);
                if ($task === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canUpdateTask($task)) {
                    return $this->forbiddenResponse($id);
                }

                $ok = $this->container['taskModificationModel']->update(['id' => $taskId, 'date_due' => $args['due_date']]);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'add_task_comment':
                $taskId = $this->requirePositiveInt($args, 'task_id', $id);
                if ($taskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                }

                if (!isset($args['comment']) || !is_string($args['comment']) || trim($args['comment']) === '') {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: comment must be a non-empty string', $id);
                }

                $task = $this->access->authorizeTask($taskId);
                if ($task === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canWriteToProject((int) $task['project_id'])) {
                    return $this->forbiddenResponse($id);
                }

                $commentId = $this->container['commentModel']->create([
                    'task_id' => $taskId,
                    'comment' => trim($args['comment']),
                    'user_id' => $this->userId, // always the token owner
                ]);
                return $this->createSuccessResponse(['comment_id' => $commentId], $id);

            // ----------------------------------------------------------------
            case 'get_users':
                return $this->createSuccessResponse($this->getSafeUsers(), $id);

            // ----------------------------------------------------------------
            case 'get_task_comments':
                $taskId = $this->requirePositiveInt($args, 'task_id', $id);
                if ($taskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                }

                $task = $this->access->authorizeTask($taskId);
                if ($task === null) {
                    return $this->forbiddenResponse($id);
                }

                return $this->createSuccessResponse($this->visibleComments($taskId), $id);

            // ----------------------------------------------------------------
            // Column management (project manager only)
            // ----------------------------------------------------------------
            case 'create_column':
                $projectId = $this->requirePositiveInt($args, 'project_id', $id);
                if ($projectId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: project_id must be a positive integer', $id);
                }

                if (!isset($args['title']) || !is_string($args['title']) || trim($args['title']) === '') {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: title must be a non-empty string', $id);
                }

                if (!$this->access->canManageBoard($projectId)) {
                    return $this->forbiddenResponse($id);
                }

                $columnId = $this->container['columnModel']->create(
                    $projectId,
                    trim($args['title']),
                    $args['task_limit'] ?? 0,
                    $args['description'] ?? ''
                );
                return $this->createSuccessResponse(['column_id' => $columnId], $id);

            // ----------------------------------------------------------------
            case 'update_column':
                $columnId = $this->requirePositiveInt($args, 'column_id', $id);
                if ($columnId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: column_id must be a positive integer', $id);
                }

                $column = $this->access->authorizeColumn($columnId);
                if ($column === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canManageBoard((int) $column['project_id'])) {
                    return $this->forbiddenResponse($id);
                }

                $title         = $args['title']       ?? $column['title'];
                $taskLimit     = isset($args['task_limit'])      ? (int) $args['task_limit']      : (int) $column['task_limit'];
                $description   = $args['description'] ?? $column['description'];
                $hideInDash    = isset($args['hide_in_dashboard']) ? (int) $args['hide_in_dashboard'] : (int) ($column['hide_in_dashboard'] ?? 0);

                $ok = $this->container['columnModel']->update($columnId, $title, $taskLimit, $description, $hideInDash);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'delete_column':
                $columnId = $this->requirePositiveInt($args, 'column_id', $id);
                if ($columnId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: column_id must be a positive integer', $id);
                }

                $column = $this->access->authorizeColumn($columnId);
                if ($column === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canManageBoard((int) $column['project_id'])) {
                    return $this->forbiddenResponse($id);
                }

                $ok = $this->container['columnModel']->remove($columnId);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'reorder_columns':
                return $this->handleReorderColumns($args, $id);

            // ----------------------------------------------------------------
            // Category management (project manager only)
            // ----------------------------------------------------------------
            case 'create_category':
                $projectId = $this->requirePositiveInt($args, 'project_id', $id);
                if ($projectId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: project_id must be a positive integer', $id);
                }

                if (!isset($args['name']) || !is_string($args['name']) || trim($args['name']) === '') {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: name must be a non-empty string', $id);
                }

                if (!$this->access->canManageBoard($projectId)) {
                    return $this->forbiddenResponse($id);
                }

                $categoryId = $this->container['categoryModel']->create([
                    'project_id'  => $projectId,
                    'name'        => trim($args['name']),
                    'description' => $args['description'] ?? '',
                ]);
                return $this->createSuccessResponse(['category_id' => $categoryId], $id);

            // ----------------------------------------------------------------
            case 'update_category':
                $categoryId = $this->requirePositiveInt($args, 'category_id', $id);
                if ($categoryId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: category_id must be a positive integer', $id);
                }

                $category = $this->access->authorizeCategory($categoryId);
                if ($category === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canManageBoard((int) $category['project_id'])) {
                    return $this->forbiddenResponse($id);
                }

                $updateData = ['id' => $categoryId];
                if (isset($args['name']))        $updateData['name']        = $args['name'];
                if (isset($args['description'])) $updateData['description'] = $args['description'];

                $ok = $this->container['categoryModel']->update($updateData);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'delete_category':
                $categoryId = $this->requirePositiveInt($args, 'category_id', $id);
                if ($categoryId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: category_id must be a positive integer', $id);
                }

                $category = $this->access->authorizeCategory($categoryId);
                if ($category === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canManageBoard((int) $category['project_id'])) {
                    return $this->forbiddenResponse($id);
                }

                $ok = $this->container['categoryModel']->remove($categoryId);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'get_categories':
                $projectId = $this->requirePositiveInt($args, 'project_id', $id);
                if ($projectId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: project_id must be a positive integer', $id);
                }

                if (!$this->access->canSeeProject($projectId)) {
                    return $this->forbiddenResponse($id);
                }

                $categories = $this->container['categoryModel']->getAll($projectId);
                return $this->createSuccessResponse(array_values($categories), $id);

            // ----------------------------------------------------------------
            // Swimlane management (project manager only)
            // ----------------------------------------------------------------
            case 'create_swimlane':
                $projectId = $this->requirePositiveInt($args, 'project_id', $id);
                if ($projectId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: project_id must be a positive integer', $id);
                }

                if (!isset($args['name']) || !is_string($args['name']) || trim($args['name']) === '') {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: name must be a non-empty string', $id);
                }

                if (!$this->access->canManageBoard($projectId)) {
                    return $this->forbiddenResponse($id);
                }

                $swimlaneId = $this->container['swimlaneModel']->create(
                    $projectId,
                    trim($args['name']),
                    $args['description'] ?? ''
                );
                return $this->createSuccessResponse(['swimlane_id' => $swimlaneId], $id);

            // ----------------------------------------------------------------
            case 'update_swimlane':
                $swimlaneId = $this->requirePositiveInt($args, 'swimlane_id', $id);
                if ($swimlaneId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: swimlane_id must be a positive integer', $id);
                }

                $swimlane = $this->access->authorizeSwimlane($swimlaneId);
                if ($swimlane === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canManageBoard((int) $swimlane['project_id'])) {
                    return $this->forbiddenResponse($id);
                }

                $updateData = [];
                if (isset($args['name']))        $updateData['name']        = $args['name'];
                if (isset($args['description'])) $updateData['description'] = $args['description'];

                $ok = $this->container['swimlaneModel']->update($swimlaneId, $updateData);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'delete_swimlane':
                $projectId  = $this->requirePositiveInt($args, 'project_id',  $id);
                $swimlaneId = $this->requirePositiveInt($args, 'swimlane_id', $id);

                if ($projectId === null || $swimlaneId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: project_id and swimlane_id must be positive integers', $id);
                }

                $swimlane = $this->access->authorizeSwimlane($swimlaneId);
                if ($swimlane === null || (int) $swimlane['project_id'] !== $projectId) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canManageBoard($projectId)) {
                    return $this->forbiddenResponse($id);
                }

                $ok = $this->container['swimlaneModel']->remove($projectId, $swimlaneId);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'get_swimlanes':
                $projectId = $this->requirePositiveInt($args, 'project_id', $id);
                if ($projectId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: project_id must be a positive integer', $id);
                }

                $includeInactive = false;
                if (array_key_exists('include_inactive', $args)) {
                    if (!is_bool($args['include_inactive'])) {
                        return $this->createToolExecutionErrorResponse('Invalid arguments: include_inactive must be a boolean', $id);
                    }
                    $includeInactive = $args['include_inactive'];
                }

                if (!$this->access->canSeeProject($projectId)) {
                    return $this->forbiddenResponse($id);
                }

                $swimlanes = $includeInactive
                    ? $this->container['swimlaneModel']->getAll($projectId)
                    : $this->container['swimlaneModel']->getAllByStatus($projectId, SwimlaneModel::ACTIVE);
                return $this->createSuccessResponse(array_values($swimlanes), $id);

            // ----------------------------------------------------------------
            case 'get_subtasks':
                $taskId = $this->requirePositiveInt($args, 'task_id', $id);
                if ($taskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                }

                if ($this->access->authorizeTask($taskId) === null) {
                    return $this->forbiddenResponse($id);
                }

                $subtasks = [];
                foreach ($this->container['subtaskModel']->getAll($taskId) as $subtask) {
                    $subtasks[] = $this->visibleSubtask($subtask);
                }
                return $this->createSuccessResponse($subtasks, $id);

            // ----------------------------------------------------------------
            case 'get_subtask':
                $subtaskId = $this->requirePositiveInt($args, 'subtask_id', $id);
                if ($subtaskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: subtask_id must be a positive integer', $id);
                }

                if ($this->access->authorizeSubtask($subtaskId) === null) {
                    return $this->forbiddenResponse($id);
                }

                $subtask = $this->container['subtaskModel']->getByIdWithDetails($subtaskId);
                if (empty($subtask)) {
                    return $this->forbiddenResponse($id);
                }

                return $this->createSuccessResponse($this->visibleSubtask($subtask), $id);

            // ----------------------------------------------------------------
            case 'create_subtask':
                $taskId = $this->requirePositiveInt($args, 'task_id', $id);
                if ($taskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                }

                if (!isset($args['title']) || !is_string($args['title']) || trim($args['title']) === '') {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: title must be a non-empty string', $id);
                }

                $task = $this->access->authorizeTask($taskId);
                if ($task === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canUpdateTask($task)) {
                    return $this->forbiddenResponse($id);
                }

                $values = [
                    'task_id' => $taskId,
                    'title'   => trim($args['title']),
                ];

                [$assigneeId, $assigneeError] = $this->resolveOptionalSubtaskAssignee($args, (int) $task['project_id'], $id);
                if ($assigneeError !== null) {
                    return $assigneeError;
                }
                if ($assigneeId !== null) {
                    $values['user_id'] = $assigneeId;
                }

                [$status, $statusError] = $this->resolveOptionalSubtaskStatus($args, $id);
                if ($statusError !== null) {
                    return $statusError;
                }
                if ($status !== null) {
                    $values['status'] = $status;
                }

                [$timeEstimated, $timeEstimatedError] = $this->resolveOptionalNonNegativeNumber($args, 'time_estimated', $id);
                if ($timeEstimatedError !== null) {
                    return $timeEstimatedError;
                }
                if ($timeEstimated !== null) {
                    $values['time_estimated'] = $timeEstimated;
                }

                [$timeSpent, $timeSpentError] = $this->resolveOptionalNonNegativeNumber($args, 'time_spent', $id);
                if ($timeSpentError !== null) {
                    return $timeSpentError;
                }
                if ($timeSpent !== null) {
                    $values['time_spent'] = $timeSpent;
                }

                [$valid] = $this->container['subtaskValidator']->validateCreation($values);
                if (!$valid) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: subtask could not be validated', $id);
                }

                $subtaskId = $this->container['subtaskModel']->create($values);
                if ($subtaskId === false || (int) $subtaskId <= 0) {
                    return $this->createToolExecutionErrorResponse('Could not create subtask', $id);
                }

                return $this->createSuccessResponse(['subtask_id' => (int) $subtaskId], $id);

            // ----------------------------------------------------------------
            case 'update_subtask':
                $subtaskId = $this->requirePositiveInt($args, 'subtask_id', $id);
                if ($subtaskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: subtask_id must be a positive integer', $id);
                }

                $subtask = $this->access->authorizeSubtask($subtaskId);
                if ($subtask === null) {
                    return $this->forbiddenResponse($id);
                }

                $currentTask = $this->access->authorizeTask((int) $subtask['task_id']);
                if ($currentTask === null || !$this->access->canUpdateTask($currentTask)) {
                    return $this->forbiddenResponse($id);
                }

                $values = [
                    'id'      => $subtaskId,
                    'task_id' => (int) $subtask['task_id'],
                ];
                $targetTask = $currentTask;

                if (array_key_exists('task_id', $args)) {
                    $targetTaskId = $this->requirePositiveInt($args, 'task_id', $id);
                    if ($targetTaskId === null) {
                        return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                    }

                    $targetTask = $this->access->authorizeTask($targetTaskId);
                    if ($targetTask === null || !$this->access->canUpdateTask($targetTask)) {
                        return $this->forbiddenResponse($id);
                    }
                    $values['task_id'] = $targetTaskId;
                }

                if (array_key_exists('title', $args)) {
                    if (!is_string($args['title']) || trim($args['title']) === '') {
                        return $this->createToolExecutionErrorResponse('Invalid arguments: title must be a non-empty string', $id);
                    }
                    $values['title'] = trim($args['title']);
                }

                [$assigneeId, $assigneeError] = $this->resolveOptionalSubtaskAssignee($args, (int) $targetTask['project_id'], $id);
                if ($assigneeError !== null) {
                    return $assigneeError;
                }
                if ($assigneeId !== null) {
                    $values['user_id'] = $assigneeId;
                }

                [$status, $statusError] = $this->resolveOptionalSubtaskStatus($args, $id);
                if ($statusError !== null) {
                    return $statusError;
                }
                if ($status !== null) {
                    $values['status'] = $status;
                }

                [$timeEstimated, $timeEstimatedError] = $this->resolveOptionalNonNegativeNumber($args, 'time_estimated', $id);
                if ($timeEstimatedError !== null) {
                    return $timeEstimatedError;
                }
                if ($timeEstimated !== null) {
                    $values['time_estimated'] = $timeEstimated;
                }

                [$timeSpent, $timeSpentError] = $this->resolveOptionalNonNegativeNumber($args, 'time_spent', $id);
                if ($timeSpentError !== null) {
                    return $timeSpentError;
                }
                if ($timeSpent !== null) {
                    $values['time_spent'] = $timeSpent;
                }

                if (array_key_exists('position', $args)) {
                    $position = $this->requirePositiveInt($args, 'position', $id);
                    if ($position === null) {
                        return $this->createToolExecutionErrorResponse('Invalid arguments: position must be a positive integer', $id);
                    }
                    $values['position'] = $position;
                }

                [$valid] = $this->container['subtaskValidator']->validateApiModification($values);
                if (!$valid) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: subtask could not be validated', $id);
                }

                $ok = $this->container['subtaskModel']->update($values);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'delete_subtask':
                $subtaskId = $this->requirePositiveInt($args, 'subtask_id', $id);
                if ($subtaskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: subtask_id must be a positive integer', $id);
                }

                $subtask = $this->access->authorizeSubtask($subtaskId);
                if ($subtask === null) {
                    return $this->forbiddenResponse($id);
                }

                $task = $this->access->authorizeTask((int) $subtask['task_id']);
                if ($task === null || !$this->access->canUpdateTask($task)) {
                    return $this->forbiddenResponse($id);
                }

                $ok = $this->container['subtaskModel']->remove($subtaskId);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            case 'get_task_files':
                $taskId = $this->requirePositiveInt($args, 'task_id', $id);
                if ($taskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                }

                if ($this->access->authorizeTask($taskId) === null) {
                    return $this->forbiddenResponse($id);
                }

                $files = [];
                foreach ($this->container['taskFileModel']->getAll($taskId) as $file) {
                    $files[] = $this->visibleTaskFile($file);
                }
                return $this->createSuccessResponse($files, $id);

            // ----------------------------------------------------------------
            case 'get_task_file':
                $fileId = $this->requirePositiveInt($args, 'file_id', $id);
                if ($fileId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: file_id must be a positive integer', $id);
                }

                $file = $this->access->authorizeTaskFile($fileId);
                if ($file === null) {
                    return $this->forbiddenResponse($id);
                }

                // Re-read through getAll join so username and user_name are present.
                $enriched = null;
                foreach ($this->container['taskFileModel']->getAll((int) $file['task_id']) as $row) {
                    if ((int) $row['id'] === $fileId) {
                        $enriched = $row;
                        break;
                    }
                }
                if ($enriched === null) {
                    return $this->forbiddenResponse($id);
                }

                return $this->createSuccessResponse($this->visibleTaskFile($enriched), $id);

            // ----------------------------------------------------------------
            case 'download_task_file':
                $fileId = $this->requirePositiveInt($args, 'file_id', $id);
                if ($fileId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: file_id must be a positive integer', $id);
                }

                $file = $this->access->authorizeTaskFile($fileId);
                if ($file === null) {
                    return $this->forbiddenResponse($id);
                }

                try {
                    $blob = base64_encode($this->container['objectStorage']->get($file['path']));
                } catch (ObjectStorageException $exception) {
                    $this->logThrowable(sprintf('Task file download failed for file %d', $fileId), $exception);
                    return $this->createToolExecutionErrorResponse('Could not download task file', $id);
                }

                return $this->createSuccessResponse([
                    'filename' => (string) $file['name'],
                    'blob'     => $blob,
                ], $id);

            // ----------------------------------------------------------------
            case 'create_task_file':
                $taskId = $this->requirePositiveInt($args, 'task_id', $id);
                if ($taskId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: task_id must be a positive integer', $id);
                }

                if (!isset($args['filename']) || !is_string($args['filename']) || trim($args['filename']) === '') {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: filename must be a non-empty string', $id);
                }

                $filename = trim($args['filename']);
                if (strpbrk($filename, "/\\\0") !== false) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: filename must not contain path separators or null bytes', $id);
                }

                if (!isset($args['blob']) || !is_string($args['blob']) || $args['blob'] === '') {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: blob must be a non-empty string', $id);
                }

                $task = $this->access->authorizeTask($taskId);
                if ($task === null) {
                    return $this->forbiddenResponse($id);
                }

                if (!$this->access->canUpdateTask($task)) {
                    return $this->forbiddenResponse($id);
                }

                try {
                    $fileId = $this->container['taskFileModel']->uploadContent($taskId, $filename, $args['blob']);
                } catch (ObjectStorageException $exception) {
                    $this->logThrowable(sprintf('Task file upload failed for task %d', $taskId), $exception);
                    return $this->createToolExecutionErrorResponse('Could not create task file', $id);
                }

                if ($fileId === false || (int) $fileId <= 0) {
                    return $this->createToolExecutionErrorResponse('Could not create task file', $id);
                }

                // uploadContent records the browser session user. Attribute the
                // file to the token owner on this session-less endpoint.
                $this->container['db']->table(TaskFileModel::TABLE)
                    ->eq('id', (int) $fileId)
                    ->update(['user_id' => $this->userId]);

                return $this->createSuccessResponse(['file_id' => (int) $fileId], $id);

            // ----------------------------------------------------------------
            case 'delete_task_file':
                $fileId = $this->requirePositiveInt($args, 'file_id', $id);
                if ($fileId === null) {
                    return $this->createToolExecutionErrorResponse('Invalid arguments: file_id must be a positive integer', $id);
                }

                $file = $this->access->authorizeTaskFile($fileId);
                if ($file === null) {
                    return $this->forbiddenResponse($id);
                }

                $task = $this->access->authorizeTask((int) $file['task_id']);
                if ($task === null || !$this->access->canUpdateTask($task)) {
                    return $this->forbiddenResponse($id);
                }

                $ok = $this->container['taskFileModel']->remove($fileId);
                return $this->createSuccessResponse(['success' => $ok], $id);

            // ----------------------------------------------------------------
            default:
                return $this->errorResponse(-32602, 'Unknown tool: ' . $toolName, $id);
        }
    }

    // -----------------------------------------------------------------------
    // Resources
    // -----------------------------------------------------------------------

    private function listResources(array $params, int|string|null $id): array
    {
        $cursor = $params['cursor'] ?? null;
        if ($cursor !== null && !is_string($cursor)) {
            return $this->errorResponse(-32602, 'Invalid params: cursor must be a string', $id);
        }

        $resources = [
            [
                'uri'         => 'kanboard://projects',
                'name'        => 'Project List',
                'description' => 'List of projects visible to you',
                'mimeType'    => 'application/json',
            ],
            [
                'uri'         => 'kanboard://users',
                'name'        => 'User List',
                'description' => 'List of users you can interact with',
                'mimeType'    => 'application/json',
            ],
        ];

        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => [
                'resources' => $this->exposedDefinitions($resources, McpCatalog::KIND_RESOURCE, 'uri'),
            ],
        ];
    }

    private function listResourceTemplates(array $params, int|string|null $id): array
    {
        $cursor = $params['cursor'] ?? null;
        if ($cursor !== null && !is_string($cursor)) {
            return $this->errorResponse(-32602, 'Invalid params: cursor must be a string', $id);
        }

        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => ['resourceTemplates' => []],
        ];
    }

    private function readResource(array $params, int|string|null $id): array
    {
        $uri = $params['uri'] ?? '';
        if (!is_string($uri) || !$this->isExposed(McpCatalog::KIND_RESOURCE, $uri)) {
            return $this->errorResponse(-32002, 'Resource not found', $id, ['uri' => $uri]);
        }

        try {
            switch ($uri) {
                case 'kanboard://projects':
                    $content = json_encode($this->visibleProjects(), JSON_PRETTY_PRINT);
                    break;

                case 'kanboard://users':
                    $content = json_encode($this->getSafeUsers(), JSON_PRETTY_PRINT);
                    break;

                default:
                    return $this->errorResponse(-32002, 'Resource not found', $id, ['uri' => $uri]);
            }

            return [
                'jsonrpc' => '2.0',
                'id'      => $id,
                'result'  => [
                    'contents' => [
                        ['uri' => $uri, 'mimeType' => 'application/json', 'text' => $content],
                    ],
                ],
            ];
        } catch (Throwable $exception) {
            $this->logThrowable('Resource read failed', $exception);
            return $this->errorResponse(-32603, 'Resource read failed', $id);
        }
    }

    // -----------------------------------------------------------------------
    // User list helper
    // -----------------------------------------------------------------------

    /**
     * Return a safe subset of user data: id, username, name only.
     *
     * App-admin: all active users.
     * Others: distinct members of visible projects.
     *
     * @return array<int,array{id:int,username:string,name:string}>
     */
    private function getSafeUsers(): array
    {
        $safe = [];

        if ($this->access->isAppAdmin()) {
            $rows = $this->container['userModel']
                ->getQuery()
                ->eq('is_active', 1)
                ->columns('id', 'username', 'name')
                ->findAll();
            foreach ($rows as $row) {
                $safe[(int) $row['id']] = [
                    'id'       => (int)    $row['id'],
                    'username' => (string) $row['username'],
                    'name'     => (string) ($row['name'] ?? ''),
                ];
            }
        } else {
            foreach ($this->access->getVisibleProjectIds() as $pid) {
                $direct = $this->container['projectUserRoleModel']->getUsers($pid);
                $grouped = $this->container['projectGroupRoleModel']->getUsers($pid);
                foreach (array_merge($direct, $grouped) as $user) {
                    $uid = (int) ($user['id'] ?? 0);
                    if ($uid === 0 || isset($safe[$uid])) {
                        continue;
                    }
                    $safe[$uid] = [
                        'id'       => $uid,
                        'username' => (string) ($user['username'] ?? ''),
                        'name'     => (string) ($user['name'] ?? ''),
                    ];
                }
            }

            if ($safe !== []) {
                $activeRows = $this->container['userModel']
                    ->getQuery()
                    ->in('id', array_keys($safe))
                    ->eq('is_active', 1)
                    ->columns('id')
                    ->findAll();
                $activeIds = [];
                foreach ($activeRows as $row) {
                    $activeIds[(int) $row['id']] = true;
                }
                $safe = array_intersect_key($safe, $activeIds);
            }
        }

        return array_values($safe);
    }

    /**
     * Projects the token user can see, without the public-access token.
     *
     * @return array<int,array<string,mixed>>
     */
    private function visibleProjects(): array
    {
        $ids = $this->access->getVisibleProjectIds();
        if ($ids === []) {
            return [];
        }

        $rows = $this->container['projectModel']->getAllByIds($ids);
        $projects = [];
        foreach ($rows as $row) {
            unset($row['token']);
            $projects[] = $row;
        }

        return $projects;
    }

    /**
     * Comments this token user is allowed to read.
     * Same visibility rules as CommentProcedure::getAllComments, using the
     * token user's application role rather than the browser session.
     * Profile fields such as email and avatar_path are omitted.
     *
     * @return array<int,array{id:int,task_id:int,user_id:int,username:string,name:string,comment:string,date_creation:int,date_modification:int,visibility:string}>
     */
    private function visibleComments(int $taskId): array
    {
        $comments = $this->container['commentModel']->getAll($taskId);
        $role = $this->access->applicationRole();
        $visible = [];

        foreach ($comments as $comment) {
            $visibility = (string) ($comment['visibility'] ?? Role::APP_USER);
            if ($role === Role::APP_MANAGER && $visibility === Role::APP_ADMIN) {
                continue;
            }
            if ($role === Role::APP_USER && $visibility !== Role::APP_USER) {
                continue;
            }
            $visible[] = [
                'id'                => (int) ($comment['id'] ?? 0),
                'task_id'           => (int) ($comment['task_id'] ?? 0),
                'user_id'           => (int) ($comment['user_id'] ?? 0),
                'username'          => (string) ($comment['username'] ?? ''),
                'name'              => (string) ($comment['name'] ?? ''),
                'comment'           => (string) ($comment['comment'] ?? ''),
                'date_creation'     => (int) ($comment['date_creation'] ?? 0),
                'date_modification' => (int) ($comment['date_modification'] ?? 0),
                'visibility'        => $visibility,
            ];
        }

        return array_values($visible);
    }

    /**
     * Subtask fields safe to return over MCP.
     * Timer fields come from the browser session and are omitted here.
     *
     * @param array<string,mixed> $subtask
     * @return array{id:int,task_id:int,title:string,user_id:int,username:string,name:string,status:int,status_name:string,time_estimated:float|int|string,time_spent:float|int|string,position:int}
     */
    private function visibleSubtask(array $subtask): array
    {
        $status = (int) ($subtask['status'] ?? SubtaskModel::STATUS_TODO);
        $statusNames = $this->container['subtaskModel']->getStatusList();

        return [
            'id'             => (int) ($subtask['id'] ?? 0),
            'task_id'        => (int) ($subtask['task_id'] ?? 0),
            'title'          => (string) ($subtask['title'] ?? ''),
            'user_id'        => (int) ($subtask['user_id'] ?? 0),
            'username'       => (string) ($subtask['username'] ?? ''),
            'name'           => (string) ($subtask['name'] ?? ''),
            'status'         => $status,
            'status_name'    => (string) ($subtask['status_name'] ?? ($statusNames[$status] ?? '')),
            'time_estimated' => $subtask['time_estimated'] ?? 0,
            'time_spent'     => $subtask['time_spent'] ?? 0,
            'position'       => (int) ($subtask['position'] ?? 0),
        ];
    }

    /**
     * Task-file metadata without storage path or etag.
     *
     * @param array<string,mixed> $file
     * @return array{id:int,task_id:int,name:string,size:int,is_image:int,date:int,user_id:int,username:string,user_name:string}
     */
    private function visibleTaskFile(array $file): array
    {
        return [
            'id'        => (int) ($file['id'] ?? 0),
            'task_id'   => (int) ($file['task_id'] ?? 0),
            'name'      => (string) ($file['name'] ?? ''),
            'size'      => (int) ($file['size'] ?? 0),
            'is_image'  => (int) ($file['is_image'] ?? 0),
            'date'      => (int) ($file['date'] ?? 0),
            'user_id'   => (int) ($file['user_id'] ?? 0),
            'username'  => (string) ($file['username'] ?? ''),
            'user_name' => (string) ($file['user_name'] ?? ''),
        ];
    }

    // -----------------------------------------------------------------------
    // Misc protocol helpers
    // -----------------------------------------------------------------------

    private function listOfferings(int|string|null $id): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['offerings' => []]];
    }

    private function ping(int|string|null $id): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => (object) []];
    }

    // -----------------------------------------------------------------------
    // Column reorder (extracted, with pre-auth gate)
    // -----------------------------------------------------------------------

    private function handleReorderColumns(array $arguments, int|string|null $id): array
    {
        try {
            [$projectId, $columnIds] = $this->sanitizeColumnReorderArguments($arguments);
        } catch (InvalidArgumentException $exception) {
            return $this->createAndLogFailure(
                'Invalid params for reorder_columns',
                $id,
                $exception->getMessage(),
                ['arguments' => $arguments]
            );
        }

        // Auth check before any state is revealed
        if (!$this->access->canManageBoard($projectId)) {
            return $this->forbiddenResponse($id);
        }

        /** @var ColumnModel $columnModel */
        $columnModel = $this->container['columnModel'];
        $currentIds  = $this->getColumnIdsSnapshot($columnModel, $projectId);

        if (($mismatchError = $this->checkColumnMismatch($columnIds, $currentIds)) !== null) {
            return $this->createAndLogFailure(
                'State mismatch for reorder_columns',
                $id,
                $mismatchError,
                ['project_id' => $projectId, 'requested' => $columnIds, 'current' => $currentIds]
            );
        }

        try {
            foreach ($columnIds as $index => $columnId) {
                $position = $index + 1;
                if ($columnModel->changePosition($projectId, $columnId, $position) !== true) {
                    throw new \RuntimeException("Kanboard core rejected position change for column {$columnId} to {$position}.");
                }
            }
        } catch (Throwable $exception) {
            return $this->createAndLogFailure(
                'Execution failed for reorder_columns',
                $id,
                'Column reorder failed during execution.',
                ['project_id' => $projectId, 'requested' => $columnIds],
                $exception
            );
        }

        return $this->createSuccessResponse(['success' => true], $id);
    }

    // -----------------------------------------------------------------------
    // Response builders
    // -----------------------------------------------------------------------

    /**
     * Unknown names and role-hidden tools share one JSON-RPC error.
     * A role-allowed tool that is switched off is Forbidden, before dispatch.
     *
     * @return array<string,mixed>|null
     */
    private function rejectHiddenOrDisabledTool(string $name, int|string|null $id): ?array
    {
        $definition = McpCatalog::find($name);
        if ($definition === null
            || $definition['kind'] !== McpCatalog::KIND_TOOL
            || !$this->access->allowsCapability($definition['capability'])
        ) {
            return $this->errorResponse(-32602, 'Unknown tool: ' . $name, $id);
        }

        if (!$this->isGatewayEnabled($name)) {
            return $this->forbiddenResponse($id);
        }

        return null;
    }

    /**
     * @param array<int,array<string,mixed>> $definitions
     * @return array<int,array<string,mixed>>
     */
    private function exposedDefinitions(array $definitions, string $kind, string $field): array
    {
        $visible = [];
        foreach ($definitions as $definition) {
            $name = $definition[$field] ?? '';
            if (is_string($name) && $this->isExposed($kind, $name)) {
                $visible[] = $definition;
            }
        }

        return $visible;
    }

    /**
     * Catalog membership, role capability, then the stored gateway bit.
     * A thrown grant lookup fails closed and must not be treated as on.
     */
    private function isExposed(string $kind, string $name): bool
    {
        $definition = McpCatalog::find($name);
        if ($definition === null || $definition['kind'] !== $kind) {
            return false;
        }

        if (!$this->access->allowsCapability($definition['capability'])) {
            return false;
        }

        return $this->isGatewayEnabled($name);
    }

    private function isGatewayEnabled(string $name): bool
    {
        if ($this->enabledEndpoints === null) {
            $this->enabledEndpoints = $this->gateway()->enabledMap($this->userId);
        }

        return $this->enabledEndpoints[$name] ?? false;
    }

    private function gateway(): McpEndpointGatewayModel
    {
        return $this->container['mcpEndpointGatewayModel'];
    }

    private function forbiddenResponse(int|string|null $id): array
    {
        return $this->createToolExecutionErrorResponse('Forbidden', $id);
    }

    private function errorResponse(int $code, string $message, int|string|null $id, mixed $data = null): array
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error];
    }

    private function createToolExecutionErrorResponse(string $message, int|string|null $id): array
    {
        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => [
                'content' => [['type' => 'text', 'text' => $message]],
                'isError' => true,
            ],
        ];
    }

    private function createSuccessResponse(mixed $result, int|string|null $id): array
    {
        return [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => [
                'content' => [
                    ['type' => 'text', 'text' => json_encode($result, JSON_PRETTY_PRINT)],
                ],
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // Task placement
    // -----------------------------------------------------------------------

    /**
     * Put a task at the top of a column. A null swimlane keeps the current one.
     *
     * Callers authorize the column and the swimlane first.
     *
     * @param array<string,mixed> $task  Row from taskFinderModel->getById()
     */
    private function moveTaskToTop(array $task, int $columnId, ?int $swimlaneId): bool
    {
        // Already at the top: movePosition returns false and writes nothing.
        // A null swimlane keeps the task's current one.
        $targetSwimlaneId = $swimlaneId ?? (int) $task['swimlane_id'];
        if (
            $columnId === (int) $task['column_id']
            && $targetSwimlaneId === (int) $task['swimlane_id']
            && (int) $task['position'] === 1
        ) {
            return true;
        }

        // $onlyOpen is false. With the default, movePosition returns true for a
        // closed task without moving it. Kanboard's own API passes false too.
        // A swimlane of 0 tells movePosition to keep the task's swimlane.
        return (bool) $this->container['taskPositionModel']->movePosition(
            (int) $task['project_id'],
            (int) $task['id'],
            $columnId,
            1,
            $swimlaneId ?? 0,
            true,
            false
        );
    }

    // -----------------------------------------------------------------------
    // Input validation helpers
    // -----------------------------------------------------------------------

    /**
     * Return a positive integer from $args[$key], or null on failure.
     *
     * @param array<string,mixed> $args
     */
    private function requirePositiveInt(array $args, string $key, int|string|null $id): ?int
    {
        if (!array_key_exists($key, $args)) {
            return null;
        }
        return $this->filterPositiveInteger($args[$key]);
    }

    /**
     * Resolve an optional swimlane that must belong to the given project.
     *
     * An omitted key is not an error. A present value must be a positive integer
     * and an active swimlane of $projectId. Unknown and cross-project ids are
     * Forbidden. A disabled swimlane is a tool error.
     *
     * @param array<string,mixed> $args
     * @return array{0:int|null,1:array<string,mixed>|null}
     */
    private function resolveOptionalSwimlaneId(array $args, int $projectId, int|string|null $id): array
    {
        if (!array_key_exists('swimlane_id', $args)) {
            return [null, null];
        }

        $swimlaneId = $this->requirePositiveInt($args, 'swimlane_id', $id);
        if ($swimlaneId === null) {
            return [null, $this->createToolExecutionErrorResponse('Invalid arguments: swimlane_id must be a positive integer', $id)];
        }

        $swimlane = $this->access->authorizeSwimlane($swimlaneId);
        if ($swimlane === null || (int) $swimlane['project_id'] !== $projectId) {
            return [null, $this->forbiddenResponse($id)];
        }
        if ((int) $swimlane['is_active'] !== SwimlaneModel::ACTIVE) {
            return [null, $this->createToolExecutionErrorResponse('The swimlane is disabled', $id)];
        }

        return [$swimlaneId, null];
    }

    /**
     * Optional subtask assignee. Omitted means leave unset; 0 means unassigned.
     *
     * @param array<string,mixed> $args
     * @return array{0:int|null,1:array<string,mixed>|null}
     */
    private function resolveOptionalSubtaskAssignee(array $args, int $projectId, int|string|null $id): array
    {
        if (!array_key_exists('user_id', $args)) {
            return [null, null];
        }

        if (is_int($args['user_id']) && $args['user_id'] === 0) {
            return [0, null];
        }
        if (is_string($args['user_id']) && trim($args['user_id']) === '0') {
            return [0, null];
        }

        $userId = $this->requirePositiveInt($args, 'user_id', $id);
        if ($userId === null) {
            return [null, $this->createToolExecutionErrorResponse('Invalid arguments: user_id must be a non-negative integer', $id)];
        }

        $assignable = $this->container['projectUserRoleModel']->getAssignableUsers($projectId);
        if (!array_key_exists($userId, $assignable)) {
            return [null, $this->createToolExecutionErrorResponse('User is not an assignable member of this project', $id)];
        }

        return [$userId, null];
    }

    /**
     * Optional subtask status: 0 todo, 1 in progress, 2 done.
     *
     * @param array<string,mixed> $args
     * @return array{0:int|null,1:array<string,mixed>|null}
     */
    private function resolveOptionalSubtaskStatus(array $args, int|string|null $id): array
    {
        if (!array_key_exists('status', $args)) {
            return [null, null];
        }

        $status = filter_var($args['status'], FILTER_VALIDATE_INT);
        if ($status === false || !in_array($status, [
            SubtaskModel::STATUS_TODO,
            SubtaskModel::STATUS_INPROGRESS,
            SubtaskModel::STATUS_DONE,
        ], true)) {
            return [null, $this->createToolExecutionErrorResponse('Invalid arguments: status must be 0, 1, or 2', $id)];
        }

        return [(int) $status, null];
    }

    /**
     * Optional non-negative number (int or float).
     *
     * @param array<string,mixed> $args
     * @return array{0:int|float|null,1:array<string,mixed>|null}
     */
    private function resolveOptionalNonNegativeNumber(array $args, string $key, int|string|null $id): array
    {
        if (!array_key_exists($key, $args)) {
            return [null, null];
        }

        $value = $args[$key];
        if (is_int($value) || is_float($value)) {
            if ($value < 0) {
                return [null, $this->createToolExecutionErrorResponse(
                    sprintf('Invalid arguments: %s must be a non-negative number', $key),
                    $id
                )];
            }

            return [$value, null];
        }

        if (is_string($value) && is_numeric(trim($value))) {
            $number = str_contains(trim($value), '.') ? (float) $value : (int) $value;
            if ($number < 0) {
                return [null, $this->createToolExecutionErrorResponse(
                    sprintf('Invalid arguments: %s must be a non-negative number', $key),
                    $id
                )];
            }

            return [$number, null];
        }

        return [null, $this->createToolExecutionErrorResponse(
            sprintf('Invalid arguments: %s must be a non-negative number', $key),
            $id
        )];
    }

    private function filterPositiveInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value)) {
            $filtered = filter_var(trim($value), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            return $filtered !== false ? (int) $filtered : null;
        }

        return null;
    }

    // -----------------------------------------------------------------------
    // Column reorder helpers
    // -----------------------------------------------------------------------

    /**
     * @param array<string,mixed> $arguments
     * @return array{0:int,1:array<int,int>}
     */
    private function sanitizeColumnReorderArguments(array $arguments): array
    {
        if (!array_key_exists('project_id', $arguments)) {
            throw new InvalidArgumentException('Invalid params: project_id is required and must be a positive integer');
        }

        $projectId = $this->filterPositiveInteger($arguments['project_id']);
        if ($projectId === null) {
            throw new InvalidArgumentException('Invalid params: project_id must be a positive integer');
        }

        if (!array_key_exists('column_ids', $arguments)) {
            throw new InvalidArgumentException('Invalid params: column_ids must be a non-empty array of positive integers');
        }

        $columnIdArgument = $arguments['column_ids'];

        if (is_string($columnIdArgument)) {
            $columnIdArgument = array_values(array_filter(
                array_map('trim', explode(',', $columnIdArgument)),
                static fn(string $value): bool => $value !== ''
            ));
        } elseif ($columnIdArgument instanceof Traversable) {
            $columnIdArgument = iterator_to_array($columnIdArgument, false);
        }

        if (!is_array($columnIdArgument) || $columnIdArgument === []) {
            throw new InvalidArgumentException('Invalid params: column_ids must be a non-empty array of positive integers');
        }

        $columnIds = [];
        foreach (array_values($columnIdArgument) as $index => $rawColumnId) {
            $columnId = $this->filterPositiveInteger($rawColumnId);
            if ($columnId === null) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid params: column_ids[%d] must be a positive integer',
                    $index
                ));
            }
            $columnIds[] = $columnId;
        }

        if (count($columnIds) !== count(array_unique($columnIds))) {
            throw new InvalidArgumentException('Invalid params: column_ids must contain unique identifiers');
        }

        return [$projectId, $columnIds];
    }

    private function checkColumnMismatch(array $requested, array $current): ?string
    {
        if (count($requested) !== count($current)) {
            return 'Invalid params: number of columns does not match.';
        }

        $missing = array_values(array_diff($current, $requested));
        $unknown = array_values(array_diff($requested, $current));

        if (empty($missing) && empty($unknown)) {
            return null;
        }

        $details = [];
        if (!empty($missing)) {
            $details[] = 'missing ids [' . implode(', ', $missing) . ']';
        }
        if (!empty($unknown)) {
            $details[] = 'unknown ids [' . implode(', ', $unknown) . ']';
        }

        return 'Invalid params: column sets do not match (' . implode('; ', $details) . ').';
    }

    /**
     * @param ColumnModel|object $columnModel
     * @return array<int,int>
     */
    private function getColumnIdsSnapshot($columnModel, int $projectId): array
    {
        if (!is_object($columnModel) || !method_exists($columnModel, 'getAll')) {
            return [];
        }

        try {
            $columns = $columnModel->getAll($projectId);
        } catch (Throwable $exception) {
            $this->logThrowable(sprintf('Failed to fetch column snapshot for project %d', $projectId), $exception);
            return [];
        }

        if (!is_array($columns)) {
            return [];
        }

        $filtered = array_filter(
            $columns,
            static fn($column): bool => is_array($column) && isset($column['id']) && (int) $column['id'] > 0
        );

        return array_values(array_map(
            static fn(array $column): int => (int) $column['id'],
            $filtered
        ));
    }

    // -----------------------------------------------------------------------
    // Logging helpers
    // -----------------------------------------------------------------------

    private function createAndLogFailure(
        string $logMessage,
        int|string|null $id,
        string $responseMessage,
        array $context,
        ?Throwable $exception = null
    ): array {
        $logContext = ['context' => $context, 'mcp_channel' => 'tool_failure'];
        if ($exception !== null) {
            $logContext['exception'] = $exception;
        }
        $this->logError($logMessage, $logContext);
        return $this->createToolExecutionErrorResponse($responseMessage, $id);
    }

    private function logError(string $message, array $context = []): void
    {
        if (isset($this->container['logger'])) {
            $this->container['logger']->error($message, $context);
        }
    }

    private function logThrowable(string $message, Throwable $throwable): void
    {
        if (isset($this->container['logger'])) {
            $this->container['logger']->error($message, ['exception' => $throwable]);
        }
    }
}
