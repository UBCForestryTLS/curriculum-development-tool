# FastAPI LO Mapping Service

## Mapping API (Bedrock refactor)

The course mapping wizard now uses `python/services/lo_mapping_api`. Laravel queues the work, calls the API in batches, imports results and saves AI suggestions. If outcomes or mapping levels change, select **Update AI Suggestions** in Step 5 to rerun the mapping. Manual mappings stay unchanged.

### Local setup

Use Python 3.11 or newer. From the project root:

```bash
cd python/services/lo_mapping_api
python3 -m venv env
source env/bin/activate
python -m pip install -r requirements-dev.txt
```

Copy `.env.example` to `.env` if you do not already have one. Set `AWS_REGION` and `LO_MAPPING_DYNAMODB_TABLE` to the Canadian region and table chosen for this environment. The example table name is a placeholder. The API needs an existing DynamoDB table with string keys `pk` (partition key) and `sk` (sort key); it does not create the table.

The example uses Bedrock model `qwen.qwen3-32b-v1:0` in `us-west-2`, with batches of up to 18 pairs and 3 concurrent Bedrock calls. Python reads `.env` from the current directory, so run these commands from `lo_mapping_api/`. Shell environment values override the file.

For local AWS access, use your configured SSO profile in this terminal:

```bash
export AWS_PROFILE=your-profile-name
aws sso login --profile "$AWS_PROFILE"
```

The AWS role needs access to the configured DynamoDB table and Bedrock model. Once the table is available, create a mapping API credential:

```bash
python -m app.manage_api_keys create
```

Copy the returned ID and secret into Laravel's server-side configuration, as shown in [Setup](./Setup.md#ai-mapping-bedrock-refactor). DynamoDB stores only the secret's hash; the original secret is shown once. To revoke a credential, run `python -m app.manage_api_keys revoke KEY_ID`.

Start the local API on a separate port from the existing services:

```bash
python -m uvicorn app.main:app --host 127.0.0.1 --port 8004
```

`GET /health` confirms the API is running, but does not check AWS access. Actual mapping requests use real DynamoDB and Bedrock, even when the API runs locally.

### Deploying the mapping API to AWS (dev)

Make sure you have the AWS CLI and SAM CLI installed and Docker running. Sign in as shown in [Local setup](#local-setup) using a profile with access to deploy the dev stack. Run the following from `python/services/lo_mapping_api/`.

```bash
aws sts get-caller-identity --profile "$AWS_PROFILE"
```

Confirm the account and role are correct, then validate [template.yaml](../python/services/lo_mapping_api/template.yaml) and build the Lambda package.

```bash
sam validate --lint --template-file template.yaml --region ca-central-1 && ./build.sh
```

Lambda uses the settings in the template. Your local `.env` stays out of the build.

By default, we use the existing `lo-mapping-dev` table in `ca-central-1` and call Qwen3 32B in `us-west-2`. Each batch processes up to 18 pairs with up to 3 concurrent Bedrock calls.

```bash
sam deploy --template-file .aws-sam/build/template.yaml \
  --stack-name lo-mapping-api-dev --region ca-central-1 --profile "$AWS_PROFILE" \
  --resolve-s3 --capabilities CAPABILITY_IAM --confirm-changeset
```

[`sam deploy`](https://docs.aws.amazon.com/serverless-application-model/latest/developerguide/sam-cli-command-reference-sam-deploy.html) uploads the build to S3 and may create a bucket for it. Review the proposed changes before confirming. The stack sets up API Gateway, one Lambda function for all routes, its IAM role and CloudWatch logs.

1. Open the `MappingApiUrl` from the deployment output with `/health` appended. You should see `{"status":"ok"}`.
2. Set `LO_MAPPING_API_URL` in `laravel/.env` to the same URL **without** `/health`. Use an API key from the same DynamoDB table.
3. Follow [Setup](./Setup.md#ai-mapping-bedrock-refactor) to clear Laravel's config and restart the mapping worker. Try **AI Suggestions** on a small test course and check that the suggestions show up without changing any manual mappings.

### Routes and tests

All `/jobs` routes require `X-API-Key-ID` and `X-API-Key-Secret`. Laravel's API client sends them automatically.

| Route | Purpose |
| --- | --- |
| `POST /jobs` | Save a job and its CLO–PLO pairs. |
| `POST /jobs/{job_id}/run` | Process one batch and return progress. |
| `GET /jobs/{job_id}` | Read saved status and counts. |
| `GET /jobs/{job_id}/results` | Read saved outcomes, with `limit` and `cursor` for pagination. |
| `POST /jobs/{job_id}/retry` | Create a new job for the finished job's failed pairs only. |

Run `python -m pytest` from `lo_mapping_api/` for the automated tests. These use simulated AWS responses. Laravel test commands are in [Setup](./Setup.md#running-tests).

### Job retention

When every pair has a result or error, the API records `completed_at` and an `expires_at` timestamp (Unix seconds). Finished jobs stay through the next full calendar month: any job finished in December expires on February 1 at midnight UTC. Reading or repeating a request does not extend this date. Expired jobs return `410 Gone` until deleted, then `404 Not Found`. Laravel's saved results and suggestions are unaffected.

Cleanup is a separate administrative command, run from `lo_mapping_api/` with an authorized AWS login:

```bash
python -m app.cleanup_expired_jobs --max-jobs 10 --pair-limit 100
```

Each run visits up to 10 expired jobs and deletes up to 100 pairs per job. It scans the table for expired summaries, so reads are not limited to those 10 jobs. Run again to finish larger jobs or continue after a failure; each summary is deleted only after its pairs. Active jobs, API keys and older records without expiry dates are left alone. Do not enable DynamoDB TTL on `expires_at`: it is only on the summary, and deleting that first would leave orphaned pairs.

When a user retries failed pairs, Laravel sends its saved inputs and exact failed pairs along with the new job ID. The API uses those inputs only if the source has expired or been deleted; successful pairs are not repeated. Other service failures still follow the existing retry limits.

For now, run the cleanup command manually. Automatic scheduling is still pending.

## Legacy SageMaker service

The remaining sections describe `python/services/lo_mapping_service`, which is kept for reference. Its Laravel routes and callback are now disabled, so the legacy `ai-suggestions-e2e` tests no longer apply to this workflow. Use the Bedrock API above and the mapping-job tests in [Setup](./Setup.md#running-tests).

## Overview

The Learning Outcome Mapping Service is a FastAPI application that maps CLOs to PLOs or standards using an LLM (Qwen/Qwen3-8B).

This service involves AWS infrastructure, persisted request state, background processing, and callbacks to Laravel tool.

## Primary Responsibility

This service is responsible for:

- accepting outcome mapping requests
- converting request data into batch transform input records
- storing job state in DynamoDB
- storing input in S3
- invoking Lambda functions to start processing
- extracting output from S3 and post-processing model output into structured mapping results
- notifying Laravel tool when results are ready

## API

### `GET /health`

Returns a simple response:

```json
{
  "status": "ok"
}
```

### `POST /map-program-outcomes`

This is the main intake endpoint for new mapping requests.

It accepts an [`OutcomeMappingRequest`](../python/services/lo_mapping_service/app/schemas.py) with:

- `course_id`
- `program_id`
- `course_learning_outcomes`
- `program_learning_outcomes`
- `mapping_scales`

Example request:

```json
{
  "course_id": 101,
  "program_id": 202,
  "course_learning_outcomes": [
    {
      "l_outcome_id": 1,
      "l_outcome": "Apply forestry principles"
    }
  ],
  "program_learning_outcomes": [
    {
      "pl_outcome_id": 2,
      "pl_outcome": "Demonstrate strong understanding of designing tools and competence"
    }
  ],
  "mapping_scales": [
    {
      "map_scale_id": 1,
      "title": "Advanced",
      "abbreviation": "A",
      "description": "Advanced Alignment"
    }
  ]
}
```

Successful responses include:

- a message from the Lambda start step
- the created batch job name
- the request record identifier of DynamoDB

### `POST /get-processed-results`

This endpoint lets Laravel tool manually request the mapping result for a specific `course_id` and `program_id` for demand-based access to results.

It:

- looks up the latest matching DynamoDB record in `AWAITING_COMPLETION` or `AWAITING_COMPLETION_FAILED`
- processes it if available
- otherwise returns a `pending` response

This acts as a catch-up mechanism when Laravel tool wants to access the results before they are automatically stored by the scheduled job.

### `POST /process-batch-transform-results`

**Note: This would no longer be required with scheduled job and demand-based access of mapping results**

This endpoint accepts a payload containing `recordsAwaitingProcessing` and schedules background post-processing using FastAPI `BackgroundTasks`.

It exists so the Lambda function does not need to block while full post-processing runs.

## End-To-End Lifecycle

The normal job lifecycle is:

1. A client requests for mapping results via AI suggests on the Laravel tool
2. The tool creates a request with course id, program id, course outcomes, program outcomes, and mapping scales to `POST /map-program-outcomes`.
3. `BatchTransformInputBuilder` creates batch transform input records and writes the generated input in S3.
4. The service creates a DynamoDB request record with metadata such as `request_id`, `course_id`, `program_id`, `status`, `input_s3_path`, and `output_s3_path`.
5. The service synchronously invokes the `start-batch-transform-job` Lambda.
6. AWS processing eventually produces output in S3.
7. Eventbridge is triggered when Sagemaker batch transform job status changes to `COMPLETE` or `FAILED`.
8. Result-processing lambda function changes the status of corresponding request in DynamoDB and triggers `start-batch-transform-job` Lambda for any requests in `PENDING` status in DynamoDB.
9. A scheduled job or demand-based request from Laravel tool causes `process_records()` to run.
10. The service reads JSONL output from S3, parses mapping results, and converts them into structured result.
11. The service posts those results to the Laravel URL.
12. The DynamoDB request record is deleted after successful completion.


## Request Record Model

The DynamoDB request store is implemented in [`LOMappingRequestDynamoDBRecord`](../python/services/lo_mapping_service/app/services/lo_mapping_request_dynamo_db_request.py).

Important record fields include:

- `request_id`
- `course_id`
- `program_id`
- `status`
- `input_s3_path`
- `output_s3_path`
- `created_at`

The service also ensures the DynamoDB table exists during FastAPI startup and uses a global secondary index on:

- `status`
- `created_at`

This index supports querying records by status and creation time.

## Result Processing Behavior

Post-processing is handled in [`process_batch_transform_results.py`](../python/services/lo_mapping_service/app/services/process_batch_transform_results.py).

The processing logic:

- reads JSONL output from S3
- extracts `generated_text`
- strips any `<think> ... </think>` tags and any generated text before `</think>`
- parses JSON result payloads, with line-based fallback
- extracts composite identifiers of the form `clo-{id}__plo-{id}`
- returns normalized results containing `clo_id`, `plo_id`, `is_mapped`, `explanation`, and `map_labels`

If a record is marked `AWAITING_COMPLETION_FAILED`, the service notifies Laravel with an empty result set instead of reading S3 output.

## Sends Processed Results To Laravel Tool

The service posts processed results to the URL configured by `LARAVEL_API_URL`.

The callback payload contains:

- `request_id`
- `course_id`
- `program_id`
- `status`
- `results`

## Runtime Dependencies

This service depends on several external systems:

- DynamoDB for request metadata and workflow status
- S3 for batch input and output storage
- Lambda for starting batch and post-processing after job completion or failure

### Key Environment Variables

- `ALLOWED_ORIGINS`
- `LO_MAPPING_DYNAMODB_REQUESTS_TABLE`
- `AWS_REGION`
- `ACCESS_KEY`
- `SECRET_KEY`
- `DYNAMODB_STATUS_INDEX`
- `LARAVEL_API_URL`

These settings control CORS, DynamoDB table access, AWS clients, and the Laravel tool target.

## Startup And Background Behavior

This service has startup behavior:

- on startup, it ensures the DynamoDB table exists
- it creates and starts an APScheduler instance
- on shutdown, it stops the scheduler

## Error Handling Notes

The service raises HTTP 500 responses when mapping request start fails, including failures during:

- input preparation
- request record creation
- Lambda invocation

During result post-processing, failures are logged and skipped per record so one bad record does not stop processing of the rest.

## Test Coverage

The service includes tests for several layers of behavior:

- **Batch transform input generation**: [`python/services/lo_mapping_service/tests/test_batch_transform_input_builder.py`](../python/services/lo_mapping_service/tests/test_batch_transform_input_builder.py)
- **DynamoDB request:**  [`python/services/lo_mapping_service/tests/test_mapping_request_repository.py`](../python/services/lo_mapping_service/tests/test_mapping_request_repository.py)
- **Lambda handlers:**
  - [`python/services/lo_mapping_service/tests/test_lambda_handler_start_batch_tranform_job.py`](../python/services/lo_mapping_service/tests/test_lambda_handler_start_batch_tranform_job.py)
  - [`python/services/lo_mapping_service/tests/test_lambda_handler_process_batch_transform_inference_results.py`](../python/services/lo_mapping_service/tests/test_lambda_handler_process_batch_transform_inference_results.py)
- **Result post-processing:** [`python/services/lo_mapping_service/tests/test_process_batch_transform_results.py`](../python/services/lo_mapping_service/tests/test_process_batch_transform_results.py)
- **LocalStack end-to-end testing (TBD)**
