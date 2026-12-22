<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class ContactController extends Controller
{
    public function sendFeedback(Request $request)
    {
        $request->validate([
            'feedback' => 'required|string|max:5000',
            'email' => 'required|email|max:254',
        ]);

        Mail::raw(
            "New Feedback Received\n\nFrom: {$request->email}\n\nFeedback:\n{$request->feedback}",
            function ($message) {
                $message->to(env('MAIL_TO_ADDRESS', 'admin@laverdadherald.com'))
                    ->subject('New Feedback - La Verdad Herald');
            }
        );

        return response()->json(['message' => 'Feedback received successfully']);
    }

    public function requestCoverage(Request $request)
    {
        $request->validate([
            'eventName' => 'required|string|max:255',
            'date' => 'required|date',
            'description' => 'required|string|max:10000',
            'contactEmail' => 'required|email|max:254',
        ]);

        Mail::raw(
            "New Coverage Request\n\nEvent: {$request->eventName}\nDate: {$request->date}\nContact: {$request->contactEmail}\n\nDescription:\n{$request->description}",
            function ($message) {
                $message->to(env('MAIL_TO_ADDRESS', 'admin@laverdadherald.com'))
                    ->subject('Coverage Request - La Verdad Herald');
            }
        );

        return response()->json(['message' => 'Coverage request received successfully']);
    }

    public function joinHerald(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'course' => 'required|string|max:255',
            'gender' => 'required|string|max:80',
            'pubName' => 'required|string|max:255',
            'specificPosition' => 'required|string|max:255',
            'classifications' => 'sometimes|array|max:20',
            'classifications.*' => 'boolean',
            'pubOption' => 'sometimes|array|max:20',
            'pubOption.*' => 'boolean',
            'designations' => 'sometimes|array|max:20',
            'designations.*' => 'boolean',
        ]);

        $classifications = json_encode($request->classifications ?? []);
        $pubOption = json_encode($request->pubOption ?? []);
        $designations = json_encode($request->designations ?? []);

        $emailBody = "New Membership Application\n\n";
        $emailBody .= "Personal Information:\n";
        $emailBody .= "Name: {$request->name}\n";
        $emailBody .= "Course & Year: {$request->course}\n";
        $emailBody .= "Gender: {$request->gender}\n\n";
        $emailBody .= "Publication Information:\n";
        $emailBody .= "Publication Name: {$request->pubName}\n";
        $emailBody .= "Classifications: {$classifications}\n";
        $emailBody .= "Publishing Option: {$pubOption}\n";
        $emailBody .= "Designations: {$designations}\n";
        $emailBody .= "Specific Position: {$request->specificPosition}\n";

        Mail::raw($emailBody, function ($message) {
            $message->to(env('MAIL_TO_ADDRESS', 'admin@laverdadherald.com'))
                ->subject('Membership Application - La Verdad Herald');
        });

        return response()->json(['message' => 'Application submitted successfully']);
    }

    public function subscribe(Request $request)
    {
        $request->validate([
            'email' => 'required|email|max:254',
            'name' => 'nullable|string|max:255',
        ]);

        $subscriberService = app(\App\Services\SubscriberService::class);
        $result = $subscriberService->subscribe(
            $request->email,
            $request->name
        );

        return response()->json([
            'message' => $result['message'],
        ], $result['success'] ? 200 : 400);
    }
}
