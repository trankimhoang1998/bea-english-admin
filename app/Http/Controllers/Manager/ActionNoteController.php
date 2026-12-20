<?php

namespace App\Http\Controllers\Manager;

use App\Enums\ActionStatus;
use App\Http\Controllers\Controller;
use App\Models\ActionNote;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ActionNoteController extends Controller
{
    public function storeForStudent(Request $request, Student $student): RedirectResponse
    {
        return $this->store($request, $student);
    }

    public function storeForTeacher(Request $request, Teacher $teacher): RedirectResponse
    {
        return $this->store($request, $teacher);
    }

    public function update(Request $request, ActionNote $actionNote): RedirectResponse
    {
        $owner = $actionNote->notable;

        try {
            $data = $this->validated($request);
        } catch (ValidationException $e) {
            return $this->redirectToOwner($owner)
                ->withErrors($e->validator, 'actionNote')
                ->withInput()
                ->with('editing_note_id', $actionNote->id);
        }

        $actionNote->update($data);

        return $this->redirectToOwner($owner)->with('success', 'Action updated.');
    }

    public function destroy(ActionNote $actionNote): RedirectResponse
    {
        $owner = $actionNote->notable;
        $actionNote->delete();

        return $this->redirectToOwner($owner)->with('success', 'Action deleted.');
    }

    private function store(Request $request, Model $owner): RedirectResponse
    {
        try {
            $data = $this->validated($request);
        } catch (ValidationException $e) {
            return $this->redirectToOwner($owner)
                ->withErrors($e->validator, 'actionNote')
                ->withInput();
        }

        $note = new ActionNote($data);
        $note->created_by = $request->user()->id;
        $owner->actionNotes()->save($note);

        return $this->redirectToOwner($owner)->with('success', 'Action added.');
    }

    private function validated(Request $request): array
    {
        return Validator::make($request->all(), [
            'action_date' => ['required', 'date_format:Y-m-d'],
            'content' => ['required', 'string', 'max:2000'],
            'status' => ['required', Rule::enum(ActionStatus::class)],
        ])->validate();
    }

    private function redirectToOwner(Model $owner): RedirectResponse
    {
        $route = $owner instanceof Teacher ? 'manager.teachers.show' : 'manager.students.show';

        return redirect(route($route, $owner) . '#actions');
    }
}
