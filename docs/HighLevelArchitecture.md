# High-Level Architecture

## Overview

This application is split into a primary Laravel web application and a set of Python services:

- `laravel/`: the main user interface of the Curriculum Mapping Tool with courses, programs, syllabi, persistence, permissions, and reporting
- `python/services/syllabi_service/`: a FastAPI service that parses uploaded syllabus files and extracts structured course data
- `python/services/lo_mapping_api/`: the new FastAPI mapping service using Bedrock, with job and pair storage in DynamoDB
- `python/services/lo_mapping_service/`: the legacy SageMaker mapping service, retained during the refactor
- `python/services/text_extraction_service/`: a FastAPI service that extracts text from PDF course materials (with Tesseract OCR if it's a scanned PDF) and also extracts likely topics based on keyword extraction and font properties

![Architecture Diagram](./images/ArchitectureDiagram.png)

The diagram predates the Bedrock mapping refactor. The current mapping flow is described below; its AWS deployment is still pending.

## Laravel Application

The Laravel application is the core platform. It is responsible for:

- authentication, authorization, and role-based access control
- course, program, syllabus, and outcome management
- admin tooling and dashboard workflows
- document generation and reporting
- queue-based background work
- persistence of entities in the relational database (PostgreSQL)

Important areas in the codebase include:

- `laravel/app/Http/Controllers/`: request handling and user workflows
- `laravel/app/Models/`: domain models such as courses, programs, outcomes, mappings, syllabi, and users
- `laravel/app/Jobs/`: background jobs, including syllabus-file processing
- `laravel/routes/web.php`: the main browser-facing routes

For a detailed explanation of how access control works in the tool, see [Role-Based Access Management](./role-based-access-management.md)

## Python Services

### Syllabi Service

`python/services/syllabi_service/` is a FastAPI application that exposes `POST /create_course_from_syllabi`.

Its responsibility is to take a syllabus file path plus the original filename, parse the document, and return structured course data such as:

- course code and number
- title, term, and year
- description
- learning outcomes
- assessment methods and weights

The parsing logic lives in `app/services/syllabus_parser.py` and uses document/text extraction libraries to convert uploaded syllabus files into structured JSON.

This service behaves as a processing service that returns extracted data back to the tool.

For service-specific notes, see [FastAPI Syllabi Service](./FastAPISyllabiService.md)

### Learning Outcome Mapping Service

`python/services/lo_mapping_api/` accepts CLO–PLO jobs, processes bounded batches through Bedrock, and stores progress and pair outcomes in DynamoDB. The same table holds hashed API credentials. Protected routes let Laravel create jobs, run batches, retrieve results and retry failed pairs.

Locally, FastAPI runs through Uvicorn. For AWS deployment, `app.handler.handler` wraps the app with Mangum so API Gateway can send requests to the routes through one Lambda handler. DynamoDB stays in Canada; Bedrock uses `us-west-2`.

See [FastAPI LO Mapping Service](./FastAPILOMappingService.md) for setup and the retained legacy SageMaker documentation.

## How The Services Interact

### 1. Syllabus Import Flow

1. A user uploads a syllabus file to the tool.
2. Laravel tool stores metadata for the uploaded file in `CourseSyllabiFile`.
3. Laravel tool dispatches `ProcessCourseSyllabiFile`.
4. The job calls the Python syllabi service using `config('services.python_api.base_url')` and `POST /create_course_from_syllabi`.
5. The Python service parses the file and returns structured course information.
6. Laravel tool creates and persists the resulting `Course`, `CourseDescription`, `LearningOutcome`, `AssessmentMethod`, and ownership records.

In this flow, communication is synchronous HTTP from the Laravel queue job to FastAPI.

### 2. Learning Outcome Mapping Flow

1. The user requests AI suggestions in the course mapping wizard. Laravel saves the inputs in `mapping_jobs` and queues `ProcessMappingJob` on the dedicated `mapping` connection and queue.
2. The worker calls the Python API to create the job and process batches. The browser polls Laravel's saved progress while this runs.
3. The API calls Bedrock for each pair and saves results or errors in DynamoDB. Job locks prevent overlapping batches.
4. Laravel imports results one page per queue execution into `mapping_job_results`. Once the final import is complete, it writes successful outcomes to `outcome_map_ai_suggestions`. Manual mappings in `outcome_maps` are left alone.
5. The wizard displays the suggestions, preserving unsaved edits. A user can request a new retry job for saved failed pairs.

The worker limits retries for temporary service failures and checks saved progress before continuing. AWS deployment and full-flow testing are still needed before finalizing batch size and concurrency.
