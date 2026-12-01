<x-mail::message>
Hello {{ $firstName }},

A new enquiry has been assigned to you in the Lyons Bowe staff dashboard.

<x-mail::table>
| Assignment | Details |
| :--- | :--- |
| Enquiry reference | {{ $assignment['reference'] }} |
| Practice area | {{ $assignment['practice_area'] }} |
| Matter type | {{ $assignment['matter_type'] }} |
| Priority | {{ $assignment['priority'] }} |
| Assigned by | {{ $assignment['assigned_by'] }} |
| Assignment date and time | {{ $assignment['assigned_at'] }} |
</x-mail::table>

<x-mail::button :url="$workUrl">
View assigned work
</x-mail::button>

Please sign in to view your assigned work.

The Lyons Bowe Team
</x-mail::message>
