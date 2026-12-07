<?php

use App\Models\Assessment;
use App\Models\Deck;
use App\Models\Project;
use App\Models\User;

function assessmentAuthHeader(User $user): array
{
    return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
}

function seedQuestionRunForAssessment(User $user): array
{
    $project = Project::factory()->for($user)->create();
    $tosRun = $project->tosRuns()->create([
        'total_items' => 1,
        'topics' => [['name' => 'Topic A', 'hours' => 1]],
        'bloom_distribution' => [
            'knowledge' => 100,
            'understand' => 0,
            'apply' => 0,
            'analyze' => 0,
            'evaluate' => 0,
            'create' => 0,
        ],
    ]);
    $questionRun = $project->questionRuns()->create([
        'tos_run_id' => $tosRun->id,
        'requested_items' => 0,
        'generated_items' => 0,
        'status' => 'completed',
    ]);

    return [$project, $questionRun];
}

test('faculty can save and retrieve assessment metadata', function () {
    $user = User::factory()->create();
    [$project, $questionRun] = seedQuestionRunForAssessment($user);

    $tosPayload = [
        [
            'topic' => 'Topic A',
            'hours' => 1,
            'bloomLevel' => 1,
            'weight' => 100,
            'items' => 1,
        ],
    ];

    $created = $this->postJson('/api/assessments', [
        'project_id' => $project->id,
        'question_run_id' => $questionRun->id,
        'title' => 'Midterm Exam',
        'exam_type' => 'midterm',
        'number_of_items' => 3,
        'tos' => $tosPayload,
    ], assessmentAuthHeader($user))->assertCreated()->json('data');

    expect($created['title'])->toBe('Midterm Exam')
        ->and($created['question_items'])->toBeArray();

    $this->getJson('/api/assessments', assessmentAuthHeader($user))
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->getJson("/api/assessments/{$created['id']}", assessmentAuthHeader($user))
        ->assertOk()
        ->assertJsonPath('data.title', 'Midterm Exam');

    $this->deleteJson("/api/assessments/{$created['id']}", [], assessmentAuthHeader($user))
        ->assertNoContent();

    expect(Assessment::query()->count())->toBe(0);
});

test('faculty can save deck linked to assessment', function () {
    $user = User::factory()->create();
    [$project, $questionRun] = seedQuestionRunForAssessment($user);

    $assessment = Assessment::query()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
        'question_run_id' => $questionRun->id,
        'title' => 'Exam',
        'exam_type' => 'final',
        'number_of_items' => 1,
        'tos' => [],
    ]);

    $this->postJson('/api/decks', [
        'title' => 'Study deck',
        'description' => 'Desc',
        'tags' => ['a', 'b'],
        'visibility' => 'private',
        'course_code' => 'CS101',
        'course_title' => 'Intro',
        'faculty_name' => 'Prof',
        'exam_type' => 'final',
        'number_of_items' => 1,
        'tos' => [['topic' => 'T', 'hours' => 1, 'bloomLevel' => 1, 'weight' => 100, 'items' => 1]],
        'questions' => [['id' => 1, 'type' => 'multiple_choice', 'bloomLevel' => 1, 'topic' => 'T', 'question' => 'Q?']],
        'source_assessment_id' => $assessment->id,
    ], assessmentAuthHeader($user))->assertCreated();

    $this->getJson('/api/decks', assessmentAuthHeader($user))
        ->assertOk()
        ->assertJsonCount(1, 'data');

    expect(Deck::query()->count())->toBe(1);
});

test('computed TOS keeps the finalized reviewed allocation', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user)->create();
    $tosRun = $project->tosRuns()->create([
        'total_items' => 4,
        'topics' => [
            ['name' => 'Topic A', 'hours' => 2],
            ['name' => 'Topic B', 'hours' => 2],
        ],
        'bloom_distribution' => [
            'remembering' => 50,
            'understanding' => 50,
        ],
    ]);
    $tosRun->allocations()->createMany([
        ['topic_name' => 'Topic A', 'topic_hours' => 2, 'topic_weight' => .5, 'bloom_level' => 'remembering', 'item_count' => 1],
        ['topic_name' => 'Topic A', 'topic_hours' => 2, 'topic_weight' => .5, 'bloom_level' => 'understanding', 'item_count' => 1],
        ['topic_name' => 'Topic B', 'topic_hours' => 2, 'topic_weight' => .5, 'bloom_level' => 'remembering', 'item_count' => 1],
        ['topic_name' => 'Topic B', 'topic_hours' => 2, 'topic_weight' => .5, 'bloom_level' => 'understanding', 'item_count' => 1],
    ]);
    $questionRun = $project->questionRuns()->create([
        'tos_run_id' => $tosRun->id,
        'requested_items' => 4,
        'generated_items' => 4,
        'status' => 'completed',
    ]);

    // Deliberately simulate model metadata drifting from the reviewed TOS.
    foreach (range(1, 4) as $sequence) {
        $questionRun->items()->create([
            'topic_name' => $sequence <= 2 ? 'Topic A' : 'Topic B',
            'bloom_level' => 'understanding',
            'question_type' => 'multiple_choice',
            'sequence' => $sequence,
            'question_text' => "Question {$sequence}",
            'options' => ['A', 'B', 'C', 'D'],
            'answer_key' => 'A',
        ]);
    }

    $assessment = Assessment::query()->create([
        'user_id' => $user->id,
        'project_id' => $project->id,
        'question_run_id' => $questionRun->id,
        'title' => 'Allocation test',
        'exam_type' => 'midterm',
        'number_of_items' => 4,
        'tos' => [],
    ]);

    $this->getJson("/api/assessments/{$assessment->id}", assessmentAuthHeader($user))
        ->assertOk()
        ->assertJsonPath('data.computed_tos.topics.0.bloom_levels.remembering.item_count', 1)
        ->assertJsonPath('data.computed_tos.topics.0.bloom_levels.remembering.item_numbers', [1])
        ->assertJsonPath('data.computed_tos.topics.0.bloom_levels.understanding.item_numbers', [2])
        ->assertJsonPath('data.computed_tos.topics.1.bloom_levels.remembering.item_numbers', [3])
        ->assertJsonPath('data.computed_tos.topics.1.bloom_levels.understanding.item_numbers', [4])
        ->assertJsonPath('data.computed_tos.totals.total_items', 4);
});
